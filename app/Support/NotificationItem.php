<?php

namespace App\Support;

use Illuminate\Notifications\DatabaseNotification;

/** Shapes a stored notification for the browser. The link is built from ids, never stored. */
final class NotificationItem
{
    /** @return array<string, mixed> */
    public static function make(DatabaseNotification $notification): array
    {
        $data = $notification->data;

        return [
            'id' => $notification->id,
            'kind' => $data['kind'] ?? null,
            'title' => $data['title'] ?? '',
            'body' => $data['body'] ?? '',
            'url' => isset($data['export_path']) ? route('reports.downloads.show', $notification->id, false) : self::url($data),
            'read' => $notification->read_at !== null,
            'at' => $notification->created_at?->toIso8601String(),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private static function url(array $data): ?string
    {
        return match (true) {
            isset($data['repair_job_id']) => route('repairs.show', $data['repair_job_id'], false),
            isset($data['transfer_id']) => route('inventory.transfers.show', $data['transfer_id'], false),
            isset($data['purchase_order_id']) => route('purchasing.orders.show', $data['purchase_order_id'], false),
            isset($data['count_id']) => route('inventory.counts.show', $data['count_id'], false),
            isset($data['adjustment_id']) => route('inventory.adjustments.show', $data['adjustment_id'], false),
            isset($data['drawer_id']) => route('cash-drawers.show', $data['drawer_id'], false),
            isset($data['low_stock']) => route('inventory.stocks.index', ['status' => 'reorder'], false),
            default => null,
        };
    }
}
