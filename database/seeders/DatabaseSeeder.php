<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Database\Seeders\Concerns\ControlsClock;
use Database\Seeders\Concerns\DemoTimeline;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use ControlsClock;

    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);

        if (app()->isProduction()) {
            return;
        }

        // The demo shop "opened" three months ago. The seeders plan their steps on one timeline, which then
        // moves the clock forward through them, so timestamps, history and the audit trail are in order.
        $timeline = new DemoTimeline(CarbonImmutable::now());
        app()->instance(DemoTimeline::class, $timeline);
        $this->setClock($timeline->now->subDays(DemoOperationsSeeder::DAYS + 1)->startOfDay());

        try {
            $this->call([DemoFoundationSeeder::class, DemoCatalogSeeder::class, DemoOperationsSeeder::class, DemoRepairSeeder::class]);
            $timeline->run();
        } finally {
            app()->forgetInstance(DemoTimeline::class);
            $this->setClock(null);
        }
    }
}
