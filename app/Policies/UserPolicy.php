<?php

namespace App\Policies;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * All-branch administrators manage anyone in their organization (only a
 * Super Administrator may manage Super Administrators). Others manage only
 * non-privileged users whose branches are all within their own.
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('users.view');
    }

    public function view(User $actor, User $target): Response
    {
        if (! $this->visible($actor, $target)) {
            return Response::denyAsNotFound();
        }

        return $actor->can('users.view') ? Response::allow() : Response::deny();
    }

    public function create(User $actor): bool
    {
        return $actor->can('users.manage');
    }

    public function update(User $actor, User $target): Response
    {
        if (! $this->visible($actor, $target)) {
            return Response::denyAsNotFound();
        }

        return $this->manageable($actor, $target)
            ? Response::allow()
            : Response::deny(__('You cannot manage this account.'));
    }

    /** Activation, deactivation and password reset; never on your own account. */
    public function administer(User $actor, User $target): Response
    {
        $response = $this->update($actor, $target);
        if ($response->denied()) {
            return $response;
        }

        return $actor->is($target)
            ? Response::deny(__('You cannot perform this action on your own account.'))
            : Response::allow();
    }

    private function visible(User $actor, User $target): bool
    {
        if ($actor->organization_id !== $target->organization_id) {
            return false;
        }
        if ($actor->is($target) || $actor->canAccessAllBranches()) {
            return true;
        }

        return array_intersect($target->accessibleBranchIds(), $actor->accessibleBranchIds()) !== [];
    }

    private function manageable(User $actor, User $target): bool
    {
        if (! $actor->can('users.manage')) {
            return false;
        }

        if ($target->hasRole(RoleName::SuperAdmin->value) && ! $actor->hasRole(RoleName::SuperAdmin->value)) {
            return false;
        }

        if ($actor->canAccessAllBranches()) {
            return true;
        }

        if ($target->isPrivileged() || $target->canAccessAllBranches()) {
            return false;
        }

        return array_diff($target->accessibleBranchIds(), $actor->accessibleBranchIds()) === [];
    }
}
