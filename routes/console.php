<?php

use Cron\CronExpression;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$telemetryCron = (string) config('flowform.telemetry.cron');

// An empty or malformed value would make every schedule:run throw, so fall back to the default.
Schedule::command('flowform:telemetry:ping')
    ->cron(CronExpression::isValidExpression($telemetryCron) ? $telemetryCron : '0 0 * * *');
