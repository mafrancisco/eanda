<?php

namespace App\Console\Commands;

use App\Services\LowStockService;
use Illuminate\Console\Command;

/** Runs every few minutes from the scheduler. Safe to run by hand. */
class NotifyLowStock extends Command
{
    protected $signature = 'inventory:low-stock';

    protected $description = 'Notify branch staff about products at or below their reorder level';

    public function handle(LowStockService $service): int
    {
        $result = $service->sweep();

        $this->info("{$result['notified']} product(s) newly low, {$result['cleared']} restocked.");

        return self::SUCCESS;
    }
}
