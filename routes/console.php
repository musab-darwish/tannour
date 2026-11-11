<?php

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
    ->withoutOverlapping();
