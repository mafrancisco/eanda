<?php

namespace App\Support;

use App\Enums\RepairStatus;
use App\Models\RepairJob;
use App\Models\User;

/**
 * Which status changes a user may make on a job. The transition map lives in
 * RepairStatus. This class adds role limits from the permission matrix.
 */
final class RepairWorkflow
{
    /** @return list<RepairStatus> */
    public static function allowedFor(User $user, RepairJob $job): array
    {
        $current = RepairStatus::tryFrom($job->status_code);

        if ($current === null) {
            return [];
        }

        return array_values(array_filter(
            $current->next(),
            fn (RepairStatus $to) => self::may($user, $job, $current, $to),
        ));
    }

    public static function may(User $user, RepairJob $job, RepairStatus $from, RepairStatus $to): bool
    {
        if (! $from->canMoveTo($to)) {
            return false;
        }

        return match ($to) {
            RepairStatus::Cancelled => $user->can('repairs.cancel') && (! $from->isWorkStarted() || $user->can('repairs.cancel-started')),
            RepairStatus::Released => $user->can('repairs.release'),
            RepairStatus::ForDiagnosis => $user->can('repairs.update-status') || $user->can('repairs.send-to-diagnosis'),
            default => $user->can('repairs.update-status')
                || ($user->can('repairs.work-status') && $job->technician_id === $user->id && $to->isTechnicianTarget()),
        };
    }
}
