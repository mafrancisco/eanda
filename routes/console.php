<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// One alert per product until it is restocked. Overlap protection stops two sweeps claiming the same rows.
Schedule::command('inventory:low-stock')->everyFiveMinutes()->withoutOverlapping();
