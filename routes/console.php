<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Rent invoices for the current period, issued before the overdue check so
// a period that starts today isn't missed.
Schedule::command('billing:generate-rent-invoices')
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->runInBackground();

// Daily overdue detection at 06:00 Africa/Dar_es_Salaam (config/app.php
// already sets the default timezone). withoutOverlapping protects against
// long runs being kicked off twice if the previous one hasn't finished.
// Leases ending in 90/60/30 days: remind owners, managers and (at 60) the
// renter. Also ends old leases once their renewal has started.
Schedule::command('leases:remind-ending')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->runInBackground();

// Preventive maintenance: open the work orders that fall due today.
Schedule::command('maintenance:run-schedules')
    ->dailyAt('06:30')
    ->withoutOverlapping()
    ->runInBackground();

// "Rent due soon" emails, a few days before each unpaid invoice is due
// (Settings → Billing; once per invoice).
Schedule::command('billing:remind-due')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('billing:detect-overdue')
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->runInBackground();

// Mobile money prompts still waiting on Selcom: Selcom asks for a status
// query every 3 minutes for unresolved transactions. Catches payments whose
// callback never arrived and expires prompts nobody paid.
// SMS delivery results NextSMS has not sent us by callback.
Schedule::command('sms:fetch-reports')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('payments:check-selcom')
    ->everyThreeMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Kupanga Tanzania: listings last 30 days; remind owners 3 days before.
Schedule::command('kupanga:remind-expiring')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->runInBackground();
