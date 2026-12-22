<?php

namespace App\Contracts;

use App\Models\RepairJob;

/**
 * Hook for telling the customer about their repair, for example by SMS or email.
 * Version 1 binds a no-op implementation. Provide a real one in a service
 * provider when a gateway is chosen. It must never throw into the workflow.
 */
interface CustomerNotifier
{
    /** @param  'received'|'ready_for_pickup'|'status_changed'|'warranty_expiring'  $event */
    public function notify(RepairJob $job, string $event): void;
}
