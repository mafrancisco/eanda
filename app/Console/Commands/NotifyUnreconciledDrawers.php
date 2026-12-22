<?php

namespace App\Console\Commands;

use App\Models\CashDrawer;
use App\Models\Organization;
use App\Services\CashNotifier;
use App\Services\SettingsService;
use Illuminate\Console\Command;

/** Runs hourly from the scheduler. Each closed drawer is reported once. */
class NotifyUnreconciledDrawers extends Command
{
    protected $signature = 'cash:unreconciled';

    protected $description = 'Tell managers about closed cash drawers that nobody has reconciled';

    public function handle(CashNotifier $notifier, SettingsService $settings): int
    {
        $count = 0;

        foreach (Organization::query()->where('is_active', true)->get() as $organization) {
            $hours = (int) $settings->get($organization->id, 'sales.drawer_unreconciled_hours', 24);

            $drawers = CashDrawer::withoutGlobalScopes()->where('organization_id', $organization->id)->where('status', CashDrawer::CLOSED)
                ->whereNull('unreconciled_notified_at')->where('closed_at', '<=', now()->subHours($hours))->get();

            foreach ($drawers as $drawer) {
                // Claim it first so a second run cannot send it again.
                $claimed = CashDrawer::withoutGlobalScopes()->whereKey($drawer->id)->whereNull('unreconciled_notified_at')->update(['unreconciled_notified_at' => now()]);
                if ($claimed === 1) {
                    $notifier->unreconciled($drawer);
                    $count++;
                }
            }
        }

        $this->info("{$count} drawer(s) reported.");

        return self::SUCCESS;
    }
}
