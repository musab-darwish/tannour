<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\SettingKey;
use App\Support\ActivityLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Backs up the bakery's data into one zip file:
 *  - database.sql: the whole database from mysqldump, with its triggers
 *    (the append-only guards are part of the data's protection);
 *  - branding/: the uploaded logo;
 *  - manifest.json: when, from which database, and a checksum of the dump.
 *
 * Photos proving deliveries never change, so they are not in every day's
 * file: each is copied once to the second place.
 *
 * The dump is checked before it is kept (mysqldump ends a complete dump
 * with "-- Dump completed"). Every backup and every failure is written to
 * the activity log, so the owner can see that backups really happen.
 */
class BackupService
{
    public const string FILE_PREFIX = 'tannour-';

    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Make a backup now. Returns the stored file's name.
     */
    public function create(): string
    {
        $workDir = storage_path('app/backup-work/'.bin2hex(random_bytes(8)));

        try {
            if (! is_dir($workDir) && ! mkdir($workDir, 0700, true)) {
                throw new RuntimeException("Cannot create the work folder [{$workDir}].");
            }

            $sqlPath = $workDir.'/database.sql';
            $this->dumpDatabase($workDir, $sqlPath);

            $name = self::FILE_PREFIX.now()->format('Y-m-d-His').'.zip';
            $zipPath = $workDir.'/'.$name;
            $this->zip($zipPath, $sqlPath);

            $stored = $this->store($zipPath, $name);
            $copied = $this->copyOff($stored, $name);
            $this->prune();

            ActivityLog::record(ActivityDescription::BackupCreated, null, [
                'attributes' => ['file' => $name, 'size' => $this->readableSize(filesize($stored)), 'copy' => $copied],
            ]);

            return $name;
        } catch (Throwable $exception) {
            ActivityLog::record(ActivityDescription::BackupFailed, null, [
                'attributes' => ['error' => mb_substr($exception->getMessage(), 0, 300)],
            ]);

            throw $exception;
        } finally {
            $this->removeDirectory($workDir);
            @rmdir(dirname($workDir));   // only when no other backup is running
        }
    }

    /**
     * Stored backups, newest first.
     *
     * @return Collection<int, array{name: string, at: Carbon, size: int}>
     */
    public function all(): Collection
    {
        $disk = Storage::disk('local');

        return collect($disk->files(config('backup.directory')))
            ->filter(fn (string $path): bool => preg_match('/^'.preg_quote(self::FILE_PREFIX, '/').'\d{4}-\d{2}-\d{2}-\d{6}\.zip$/', basename($path)) === 1)
            ->map(fn (string $path): array => [
                'name' => basename($path),
                'at' => Carbon::createFromTimestamp($disk->lastModified($path)),
                'size' => $disk->size($path),
            ])
            ->sortByDesc('name')
            ->values();
    }

    /**
     * @return array{name: string, at: Carbon, size: int}|null
     */
    public function latest(): ?array
    {
        return $this->all()->first();
    }

    /** Whether the owner should be warned: no backup, or none recent enough. */
    public function isStale(): bool
    {
        $latest = $this->latest();

        return $latest === null || $latest['at']->lt(now()->subHours(config('backup.stale_after_hours')));
    }

    private function dumpDatabase(string $workDir, string $sqlPath): void
    {
        $connection = config('database.connections.'.config('database.default'));

        // The password goes in a file only this process reads, never on the
        // command line, where other users of the server could see it.
        $credentials = $workDir.'/client.cnf';
        file_put_contents($credentials, implode("\n", [
            '[client]',
            'user="'.addcslashes((string) $connection['username'], '"\\').'"',
            'password="'.addcslashes((string) $connection['password'], '"\\').'"',
            'host="'.addcslashes((string) $connection['host'], '"\\').'"',
            'port='.(int) $connection['port'],
            '',
        ]));
        @chmod($credentials, 0600);

        $process = new Process([
            config('backup.mysqldump'),
            '--defaults-extra-file='.$credentials,
            '--single-transaction',
            '--routines',
            '--triggers',
            '--hex-blob',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '--result-file='.$sqlPath,
            $connection['database'],
        ]);
        $process->setTimeout(600);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('mysqldump failed: '.trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        if (! is_file($sqlPath) || filesize($sqlPath) === 0 || ! str_contains($this->tail($sqlPath), '-- Dump completed')) {
            throw new RuntimeException('The database dump is incomplete.');
        }
    }

    private function zip(string $zipPath, string $sqlPath): void
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot create the backup file.');
        }

        $zip->addFile($sqlPath, 'database.sql');

        $logo = $this->settings->get(SettingKey::BakeryLogo);
        if ($logo !== '' && Storage::disk(SettingsService::LOGO_DISK)->exists($logo)) {
            $zip->addFile(Storage::disk(SettingsService::LOGO_DISK)->path($logo), $logo);
        }

        $zip->addFromString('manifest.json', (string) json_encode([
            'app' => config('app.name'),
            'created_at' => now()->toIso8601String(),
            'database' => config('database.connections.'.config('database.default').'.database'),
            'database_sha256' => hash_file('sha256', $sqlPath),
            'logo' => $logo !== '' ? $logo : null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if (! $zip->close()) {
            throw new RuntimeException('Cannot write the backup file.');
        }
    }

    private function store(string $zipPath, string $name): string
    {
        $disk = Storage::disk('local');
        $path = config('backup.directory').'/'.$name;

        $stream = fopen($zipPath, 'rb');
        $disk->writeStream($path, $stream);
        is_resource($stream) && fclose($stream);

        if (! $disk->exists($path) || $disk->size($path) !== filesize($zipPath)) {
            throw new RuntimeException('The backup was not stored completely.');
        }

        return $disk->path($path);
    }

    /**
     * Copy to the second place, when one is set. Returns where, or null.
     */
    private function copyOff(string $stored, string $name): ?string
    {
        $target = config('backup.copy_to');

        if (blank($target)) {
            return null;
        }

        if (! is_dir($target) || ! is_writable($target)) {
            throw new RuntimeException("The copy folder [{$target}] is missing or not writable.");
        }

        $copy = rtrim($target, '/\\').DIRECTORY_SEPARATOR.$name;

        if (! copy($stored, $copy) || filesize($copy) !== filesize($stored)) {
            throw new RuntimeException("The backup could not be copied to [{$target}].");
        }

        $this->copyPhotos(rtrim($target, '/\\').DIRECTORY_SEPARATOR.InitiativeBreadService::PROOF_DIRECTORY);

        return $target;
    }

    private function copyPhotos(string $folder): void
    {
        $disk = Storage::disk(InitiativeBreadService::PROOF_DISK);

        foreach ($disk->files(InitiativeBreadService::PROOF_DIRECTORY) as $photo) {
            $copy = $folder.DIRECTORY_SEPARATOR.basename($photo);

            if (is_file($copy) && filesize($copy) === $disk->size($photo)) {
                continue;
            }

            if ((! is_dir($folder) && ! mkdir($folder, 0700)) || ! copy($disk->path($photo), $copy)) {
                throw new RuntimeException("A photo could not be copied to [{$folder}].");
            }
        }
    }

    /**
     * Delete backups older than the configured days, in both places. Only
     * files named like our backups are ever touched.
     */
    private function prune(): void
    {
        $cutoff = now()->subDays(max(1, config('backup.keep_days')));

        foreach ($this->all() as $backup) {
            if ($backup['at']->lt($cutoff)) {
                Storage::disk('local')->delete(config('backup.directory').'/'.$backup['name']);
            }
        }

        $target = config('backup.copy_to');

        if (blank($target) || ! is_dir($target)) {
            return;
        }

        foreach (glob(rtrim($target, '/\\').DIRECTORY_SEPARATOR.self::FILE_PREFIX.'*.zip') ?: [] as $file) {
            if (preg_match('/^'.preg_quote(self::FILE_PREFIX, '/').'\d{4}-\d{2}-\d{2}-\d{6}\.zip$/', basename($file)) === 1 && filemtime($file) < $cutoff->getTimestamp()) {
                @unlink($file);
            }
        }
    }

    /** The last bytes of a file, where mysqldump writes its completion line. */
    private function tail(string $path): string
    {
        $handle = fopen($path, 'rb');
        fseek($handle, max(0, filesize($path) - 512));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        return $tail;
    }

    private function readableSize(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($directory.'/'.$entry);
            }
        }

        @rmdir($directory);
    }
}
