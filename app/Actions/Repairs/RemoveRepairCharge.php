<?php

namespace App\Actions\Repairs;

use App\Models\RepairJob;
use App\Models\RepairLabor;
use App\Services\RepairTotals;
use Illuminate\Support\Facades\DB;

class RemoveRepairCharge
{
    public function __construct(private readonly RepairTotals $totals) {}

    public function handle(RepairJob $job, RepairLabor $line): void
    {
        DB::transaction(function () use ($job, $line): void {
            /** @var RepairJob $locked */
            $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            $line->delete();
            $this->totals->refresh($locked);
        });
    }
}
