<?php

use App\Models\SubsidizedClaim;
use App\Support\DemoMode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * The daily backup. The scheduler itself must be running on the server:
 * `php artisan schedule:run` every minute (cron on Linux, Task Scheduler
 * on Windows), or `php artisan schedule:work` kept open.
 */
Schedule::command('app:backup')
    ->dailyAt(config('backup.daily_at'))
    ->withoutOverlapping()
    ->skip(fn (): bool => DemoMode::on());

// The hashed ID numbers of people who bought subsidized bread: kept a week.
Schedule::command('model:prune', ['--model' => [SubsidizedClaim::class]])->dailyAt('05:00');

// The demo site's data is built again, so it always ends at the present.
Schedule::command('demo:reset')
    ->cron('30 4,10,16,22 * * *')
    ->when(fn (): bool => DemoMode::on());
