<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Backs up the database and the logo now. Runs every day on its own
 * through the scheduler (routes/console.php); run it by hand before an
 * update or anything risky.
 */
#[Signature('app:backup')]
#[Description('Back up the database and uploaded files now')]
class Backup extends Command
{
    public function handle(BackupService $backups): int
    {
        try {
            $name = $backups->create();
        } catch (Throwable $exception) {
            $this->error('فشلت النسخة الاحتياطية: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("أُخذت النسخة الاحتياطية: {$name}");

        return self::SUCCESS;
    }
}
