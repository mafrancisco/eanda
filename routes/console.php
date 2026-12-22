<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// One alert per product until it is restocked. Overlap protection stops two sweeps claiming the same rows.
// Closed drawers that nobody has reconciled are reported once, after the configured number of hours.
// Queued report exports are kept for a week.
// Warranties ending soon are reported once each. Hourly, so every organization's morning is covered whatever its timezone.
Schedule::command('reports:prune-exports')->dailyAt('02:30');
Schedule::command('warranty:remind')->hourly()->withoutOverlapping();
Schedule::command('cash:unreconciled')->hourly()->withoutOverlapping();
Schedule::command('inventory:low-stock')->everyFiveMinutes()->withoutOverlapping();
