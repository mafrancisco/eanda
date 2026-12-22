<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\CashDrawer;
use App\Models\User;
use App\Notifications\StockNotification;

/**
 * In-app notifications for cash. Sent by the scheduler, so no one is the actor. A notification
 * problem never breaks anything.
 */
class CashNotifier
{
    public function __construct(private readonly NotificationPreferences $preferences) {}

    public function unreconciled(CashDrawer $drawer): void
    {
        try {
            $drawer->loadMissing('cashier:id,name');
            $title = __('A drawer is waiting to be reconciled');
            $body = __(':name closed it on :date. Variance :variance.', [
                'name' => $drawer->cashier->name,
                'date' => $drawer->closed_at?->format('M j'),
                'variance' => $drawer->variance,
            ]);

            $recipients = User::query()->where('is_active', true)->permission('cash-drawer.reconcile')->get()
                ->filter(fn (User $u) => $u->canAccessBranch($drawer->branch_id) && $u->id !== $drawer->cashier_id);

            foreach ($recipients as $recipient) {
                if ($this->preferences->enabled($recipient, NotificationType::DrawerUnreconciled, $drawer->branch_id)) {
                    $recipient->notify(new StockNotification(NotificationType::DrawerUnreconciled, $drawer->branch_id, $title, $body, drawerId: $drawer->id));
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
