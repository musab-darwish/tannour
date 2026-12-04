<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\SettingKey;
use App\Models\Activity;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * Runs the real mysqldump against the test database. The test data itself
 * lives in a transaction mysqldump cannot see, so these tests check the
 * structure (tables, triggers) and the handling, not row counts; a full
 * restore was checked by hand (see PROGRESS.md).
 */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $copyTo;

    protected function setUp(): void
    {
        parent::setUp();

        // Before any skip: tearDown() cleans this folder either way.
        $this->copyTo = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tannour-backup-copy-'.bin2hex(random_bytes(4));

        $mysqldump = config('backup.mysqldump');

        if ($mysqldump === 'mysqldump' ? ! $this->onPath('mysqldump') : ! is_file($mysqldump)) {
            $this->markTestSkipped('mysqldump is not available on this machine.');
        }

        Storage::fake('local');

        mkdir($this->copyTo);
        config(['backup.copy_to' => $this->copyTo]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->copyTo);

        parent::tearDown();
    }

    private function onPath(string $program): bool
    {
        return trim((string) shell_exec((PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ').$program)) !== '';
    }

    public function test_a_backup_holds_the_whole_database_with_its_guards_and_a_manifest(): void
    {
        $name = app(BackupService::class)->create();

        Storage::disk('local')->assertExists('backups/'.$name);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path('backups/'.$name)));

        $sql = $zip->getFromName('database.sql');
        $this->assertStringContainsString('CREATE TABLE `invoices`', $sql);
        $this->assertStringContainsString('invoices_guard_update', $sql);   // the append-only triggers come along
        $this->assertStringContainsString('-- Dump completed', $sql);

        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $this->assertSame(hash('sha256', $sql), $manifest['database_sha256']);
        $zip->close();

        // A second copy elsewhere, identical.
        $this->assertFileEquals(Storage::disk('local')->path('backups/'.$name), $this->copyTo.DIRECTORY_SEPARATOR.$name);

        $this->assertSame(1, Activity::where('description', ActivityDescription::BackupCreated->value)->count());
        $this->assertDirectoryDoesNotExist(storage_path('app/backup-work'));
    }

    public function test_old_backups_are_pruned_and_nothing_else_is_touched(): void
    {
        $disk = Storage::disk('local');
        $disk->put('backups/tannour-2020-01-01-000000.zip', 'old');
        touch($disk->path('backups/tannour-2020-01-01-000000.zip'), now()->subDays(40)->getTimestamp());
        $disk->put('backups/tannour-2026-01-01-000000.zip', 'recent');
        $disk->put('backups/notes.txt', 'not a backup');
        touch($disk->path('backups/notes.txt'), now()->subDays(400)->getTimestamp());

        $oldCopy = $this->copyTo.DIRECTORY_SEPARATOR.'tannour-2020-01-01-000000.zip';
        file_put_contents($oldCopy, 'old');
        touch($oldCopy, now()->subDays(40)->getTimestamp());
        $foreign = $this->copyTo.DIRECTORY_SEPARATOR.'family-photos.zip';
        file_put_contents($foreign, 'someone else\'s file');
        touch($foreign, now()->subDays(400)->getTimestamp());

        app(BackupService::class)->create();

        $disk->assertMissing('backups/tannour-2020-01-01-000000.zip');
        $disk->assertExists('backups/tannour-2026-01-01-000000.zip');
        $disk->assertExists('backups/notes.txt');
        $this->assertFileDoesNotExist($oldCopy);
        $this->assertFileExists($foreign);
    }

    public function test_a_failed_backup_says_so_and_keeps_nothing_half_made(): void
    {
        config(['backup.mysqldump' => base_path('missing-mysqldump.exe')]);

        try {
            app(BackupService::class)->create();
            $this->fail('A backup without mysqldump succeeded.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], Storage::disk('local')->files('backups'));
        $this->assertSame(1, Activity::where('description', ActivityDescription::BackupFailed->value)->count());
        $this->assertDirectoryDoesNotExist(storage_path('app/backup-work'));

        $this->artisan('app:backup')->assertFailed();
    }

    public function test_a_missing_copy_folder_fails_the_backup_loudly(): void
    {
        config(['backup.copy_to' => $this->copyTo.DIRECTORY_SEPARATOR.'unplugged-usb']);

        $this->expectException(RuntimeException::class);
        app(BackupService::class)->create();
    }

    public function test_the_logo_travels_with_the_backup(): void
    {
        Storage::disk('local')->put('branding/logo-test.png', 'png bytes');
        Setting::query()->updateOrCreate(['key' => SettingKey::BakeryLogo->value], ['value' => 'branding/logo-test.png']);

        $name = app(BackupService::class)->create();

        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path('backups/'.$name));
        $this->assertSame('png bytes', $zip->getFromName('branding/logo-test.png'));
        $this->assertSame('branding/logo-test.png', json_decode($zip->getFromName('manifest.json'), true)['logo']);
        $zip->close();
    }

    public function test_delivery_photos_are_copied_once_to_the_second_place(): void
    {
        Storage::disk('local')->put('proofs/first.jpg', 'first photo');
        app(BackupService::class)->create();

        $copy = $this->copyTo.DIRECTORY_SEPARATOR.'proofs'.DIRECTORY_SEPARATOR;
        $this->assertSame('first photo', file_get_contents($copy.'first.jpg'));
        touch($copy.'first.jpg', 1000000);

        Storage::disk('local')->put('proofs/second.jpg', 'second photo');
        $this->travel(1)->minutes();
        app(BackupService::class)->create();

        clearstatcache();
        $this->assertSame('second photo', file_get_contents($copy.'second.jpg'));
        $this->assertSame(1000000, filemtime($copy.'first.jpg'));
    }

    public function test_without_a_second_place_the_backup_is_kept_once_and_old_ones_still_go(): void
    {
        config(['backup.copy_to' => null]);
        Storage::disk('local')->put('backups/tannour-2020-01-01-000000.zip', 'old');
        touch(Storage::disk('local')->path('backups/tannour-2020-01-01-000000.zip'), now()->subDays(40)->getTimestamp());

        $name = app(BackupService::class)->create();

        Storage::disk('local')->assertExists('backups/'.$name);
        Storage::disk('local')->assertMissing('backups/tannour-2020-01-01-000000.zip');
        $this->assertNull(Activity::where('description', ActivityDescription::BackupCreated->value)->sole()->attribute_changes->get('attributes')['copy']);
    }

    public function test_the_command_reports_the_file_it_made(): void
    {
        $this->artisan('app:backup')
            ->expectsOutputToContain('أُخذت النسخة الاحتياطية: tannour-')
            ->assertSuccessful();
    }

    // ---- Telling the owner -----------------------------------------------------------------

    public function test_the_owner_is_warned_when_there_is_no_recent_backup(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($owner)->get(route('home'))->assertSee('لا توجد أي نسخة احتياطية للبيانات بعد.');
        $this->actingAs($cashier)->get(route('home'))->assertDontSee('نسخة احتياطية');

        Storage::disk('local')->put('backups/tannour-2026-01-01-000000.zip', 'x');
        touch(Storage::disk('local')->path('backups/tannour-2026-01-01-000000.zip'), now()->subDays(3)->getTimestamp());
        $this->assertTrue(app(BackupService::class)->isStale());
        $this->actingAs($owner)->get(route('home'))->assertSee('آخر نسخة احتياطية');

        app(BackupService::class)->create();
        $this->assertFalse(app(BackupService::class)->isStale());
        $this->actingAs($owner)->get(route('home'))->assertDontSee('بلا نسخة احتياطية قد تضيع');
    }
}
