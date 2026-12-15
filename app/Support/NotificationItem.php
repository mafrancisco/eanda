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
            'url' => isset($data['repair_job_id']) ? route('repairs.show', $data['repair_job_id'], false) : null,
            'read' => $notification->read_at !== null,
            'at' => $notification->created_at?->toIso8601String(),
        ];
    }
}
