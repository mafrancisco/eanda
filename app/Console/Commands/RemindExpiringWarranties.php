<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\RepairWarranty;
use App\Services\RepairNotifier;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Runs hourly from the scheduler. Each warranty is reminded once per end date. */
class RemindExpiringWarranties extends Command
{
    protected $signature = 'warranty:remind';

    protected $description = 'Tell everyone in the branch about repair warranties that end soon';

    public function handle(RepairNotifier $notifier, SettingsService $settings): int
    {
        $count = 0;

        foreach (Organization::query()->where('is_active', true)->get() as $organization) {
            $days = (int) $settings->get($organization->id, 'operations.warranty_reminder_days', 7);
            if ($days <= 0) {
                continue;
            }

            // End dates are calendar days in the shop's own timezone.
            $today = CarbonImmutable::now($organization->timezone ?: config('app.timezone'))->toDateString();
            $until = CarbonImmutable::parse($today)->addDays($days)->toDateString();

            $warranties = RepairWarranty::withoutGlobalScopes()->where('organization_id', $organization->id)
                ->where('status', 'active')->whereNull('reminder_sent_at')
                ->whereBetween('end_date', [$today, $until])
                ->with(['repairJob' => fn ($q) => $q->withoutGlobalScopes()])
                ->get();

            foreach ($warranties as $warranty) {
                // Claim it first so a second run cannot send it again.
                $claimed = RepairWarranty::withoutGlobalScopes()->whereKey($warranty->id)->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()]);
                if ($claimed === 1) {
                    $notifier->warrantyExpiring($warranty);
                    $count++;
                }
            }
        }

        $this->info("{$count} warranty reminder(s) sent.");

        return self::SUCCESS;
    }
}
