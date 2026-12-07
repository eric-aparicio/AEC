<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule AEC Watchdog
Schedule::command('aec:watchdog')->hourly();

// GDPR: anonymize data past the retention period
Schedule::command('aec:retention')->dailyAt('03:00');
