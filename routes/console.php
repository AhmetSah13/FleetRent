<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Read-only overdue rentals report. Frequency: OVERDUE_CHECK_CRON (default hourly).
Schedule::command('rentals:check-overdue')
    ->cron(config('rental.overdue_check_cron'))
    ->withoutOverlapping()
    ->onOneServer();
