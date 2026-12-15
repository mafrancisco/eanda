<?php

namespace App\Support;

use App\Enums\RepairStatus;
use App\Models\RepairJob;
use Illuminate\Support\Carbon;

/** Shapes a repair job for list and board pages. Relations must be loaded: customer, device, technician, branch. */
final class RepairRow
{
    /** @return array{code: string, label: string, color: string} */
    public static function status(string $code): array
    {
        $status = RepairStatus::tryFrom($code);

        return ['code' => $code, 'label' => $status?->label() ?? $code, 'color' => $status?->color() ?? 'slate'];
    }

    /** Today's date in the business time zone, as Y-m-d. */
    public static function today(string $timezone): string
    {
        return Carbon::now($timezone)->toDateString();
    }

    /** @return array<string, mixed> */
    public static function make(RepairJob $job, string $today): array
    {
        $status = RepairStatus::tryFrom($job->status_code);

        return [
            'id' => $job->id,
            'tracking_number' => $job->tracking_number,
            'customer' => $job->customer->full_name,
            'phone' => $job->customer->phone,
            'device' => trim("{$job->device->brand_text} {$job->device->model_text}"),
            'technician' => $job->technician?->name,
            'branch' => $job->branch->code,
            'status' => self::status($job->status_code),
            'priority' => $job->priority,
            'received_at' => $job->received_at->toIso8601String(),
            'estimated_completion_at' => $job->estimated_completion_at?->toIso8601String(),
            'is_overdue' => $job->estimated_completion_at !== null
                && $status !== null && ! $status->isTerminal()
                && $job->estimated_completion_at->toDateString() < $today,
        ];
    }
}
