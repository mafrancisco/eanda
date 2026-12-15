<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use Illuminate\Notifications\Notification;

/** In-app notification about a repair job. Stores plain text and ids only, never the passcode. */
class RepairNotification extends Notification
{
    public function __construct(
        public readonly NotificationType $kind,
        public readonly int $repairJobId,
        public readonly int $branchId,
        public readonly string $trackingNumber,
        public readonly string $title,
        public readonly string $body,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind->value,
            'repair_job_id' => $this->repairJobId,
            'branch_id' => $this->branchId,
            'tracking_number' => $this->trackingNumber,
            'title' => $this->title,
            'body' => $this->body,
        ];
    }
}
