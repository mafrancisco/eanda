<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\ControlsClock;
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

        // The demo shop "opened" 30 days ago. The clock then moves forward through the repair
        // history so timestamps, status history and the audit trail are in order.
        $this->setClock(now()->subDays(30));

        try {
            $this->call([DemoFoundationSeeder::class, DemoCatalogSeeder::class, DemoRepairSeeder::class]);
        } finally {
            $this->setClock(null);
        }
    }
}
