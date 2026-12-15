<?php

namespace App\Policies;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class BranchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('branches.view');
    }

    public function view(User $user, Branch $branch): Response
    {
        if (! $user->canAccessBranch($branch)) {
            return Response::denyAsNotFound();
        }

        return $user->can('branches.view') ? Response::allow() : Response::deny();
    }

    public function create(User $user): bool
    {
        return $user->can('branches.manage');
    }

    /** Full edit: code, manager, activation. */
    public function update(User $user, Branch $branch): Response
    {
        if (! $user->canAccessBranch($branch)) {
            return Response::denyAsNotFound();
        }

        return $user->can('branches.manage') ? Response::allow() : Response::deny();
    }

    /** Contact details, hours and branch settings only. */
    public function updateSettings(User $user, Branch $branch): Response
    {
        if (! $user->canAccessBranch($branch)) {
            return Response::denyAsNotFound();
        }

        return $user->can('branches.manage') || $user->can('branches.settings') ? Response::allow() : Response::deny();
    }
}
