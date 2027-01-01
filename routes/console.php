<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Called inside the cron process. Schedule::command() would start another PHP process, which many
// shared hosts forbid. The lock ends after an hour, so a killed run cannot stop later reminders.
Schedule::call(fn (): bool => Artisan::call('ird:send-filing-reminders') === 0)
    ->name('ird:send-filing-reminders')
    ->dailyAt('08:30')
    ->timezone('Asia/Kathmandu')
    ->withoutOverlapping(60);

Schedule::call(fn (): bool => Artisan::call('cloud:send-reminders') === 0)
    ->name('cloud:send-reminders')
    ->dailyAt('09:00')
    ->timezone('Asia/Kathmandu')
    ->withoutOverlapping(60);
