<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use Illuminate\Notifications\Notification;

/** In-app notification about a stock document. Stores plain text and ids only. */
class StockNotification extends Notification
{
    public function __construct(
        public readonly NotificationType $kind,
        public readonly int $branchId,
        public readonly string $title,
        public readonly string $body,
        public readonly ?int $transferId = null,
        public readonly ?int $adjustmentId = null,
        public readonly ?int $countId = null,
        public readonly ?int $purchaseOrderId = null,
        public readonly bool $lowStock = false,
        public readonly ?int $drawerId = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return array_filter([
            'kind' => $this->kind->value,
            'branch_id' => $this->branchId,
            'title' => $this->title,
            'body' => $this->body,
            'transfer_id' => $this->transferId,
            'adjustment_id' => $this->adjustmentId,
            'count_id' => $this->countId,
            'purchase_order_id' => $this->purchaseOrderId,
            'low_stock' => $this->lowStock ?: null,
            'drawer_id' => $this->drawerId,
        ], fn ($v) => $v !== null);
    }
}
