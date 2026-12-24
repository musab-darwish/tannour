<?php

namespace App\Console\Commands;

use App\Support\DemoMode;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Builds the demo site's data again, so it always ends at the present and
 * nothing a visitor wrote stays. It ERASES the database: it runs only
 * with DEMO_MODE on and on a database whose name says "demo".
 *
 * Visitors see the "back shortly" page for the few seconds it takes.
 */
#[Signature('demo:reset')]
#[Description('Erase the demo database and build its months again (demo site only)')]
class ResetDemo extends Command
{
    public function handle(): int
    {
        $database = DB::connection()->getDatabaseName();

        if (! DemoMode::mayErase($database)) {
            $this->error("لم يُمسح شيء: قاعدة «{$database}» ليست قاعدة عرض. يلزم DEMO_MODE=true واسم قاعدة فيه demo.");

            return self::FAILURE;
        }

        $this->callSilently('down', ['--retry' => 15, '--refresh' => 15]);

        try {
            $this->call('migrate:fresh', ['--force' => true, '--seed' => true, '--seeder' => DemoSeeder::class]);
        } finally {
            $this->callSilently('up');
        }

        return self::SUCCESS;
    }
}
