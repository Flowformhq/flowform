<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

function telemetryPingExpression(): ?string
{
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains((string) $event->command, 'flowform:telemetry:ping'));

    return $event?->expression;
}

afterEach(function () {
    putenv('FLOWFORM_TELEMETRY_CRON');
    unset($_ENV['FLOWFORM_TELEMETRY_CRON'], $_SERVER['FLOWFORM_TELEMETRY_CRON']);
});

test('the telemetry ping runs daily at midnight by default', function () {
    expect(telemetryPingExpression())->toBe('0 0 * * *');
});

test('FLOWFORM_TELEMETRY_CRON changes when the telemetry ping runs', function () {
    putenv('FLOWFORM_TELEMETRY_CRON=30 4 * * *');
    $_ENV['FLOWFORM_TELEMETRY_CRON'] = $_SERVER['FLOWFORM_TELEMETRY_CRON'] = '30 4 * * *';
    $this->refreshApplication();

    expect(telemetryPingExpression())->toBe('30 4 * * *');
});

test('an invalid FLOWFORM_TELEMETRY_CRON falls back to daily at midnight', function (string $value) {
    putenv("FLOWFORM_TELEMETRY_CRON={$value}");
    $_ENV['FLOWFORM_TELEMETRY_CRON'] = $_SERVER['FLOWFORM_TELEMETRY_CRON'] = $value;
    $this->refreshApplication();

    expect(telemetryPingExpression())->toBe('0 0 * * *');
    $this->artisan('schedule:list')->assertSuccessful();
})->with(['empty' => '', 'not a cron expression' => 'daily']);
