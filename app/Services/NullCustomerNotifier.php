<?php

namespace App\Services;

use App\Contracts\CustomerNotifier;
use App\Models\RepairJob;

class NullCustomerNotifier implements CustomerNotifier
{
    public function notify(RepairJob $job, string $event): void
    {
        // No SMS or email gateway is configured in version 1.
    }
}
