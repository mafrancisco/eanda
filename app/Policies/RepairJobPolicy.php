<?php

namespace App\Policies;

use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Branch isolation comes from the BelongsToBranch scope (foreign branches give 404).
 * Users with repairs.view but not repairs.view-all see only jobs assigned to them.
 */
class RepairJobPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('repairs.view');
    }

    public function view(User $user, RepairJob $job): Response
    {
        if (! $user->can('repairs.view')) {
            return Response::deny();
        }

        if (! $user->can('repairs.view-all') && $job->technician_id !== $user->id) {
            return Response::denyAsNotFound();
        }

        return Response::allow();
    }

    public function create(User $user): bool
    {
        return $user->can('repairs.create');
    }
}
