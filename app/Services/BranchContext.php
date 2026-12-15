<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;

/**
 * The branch a user is currently working in. Stored in the session and
 * validated against the user's assignments on every read. A null current
 * branch means "all branches" and is only allowed for all-branch users.
 */
class BranchContext
{
    public const SESSION_KEY = 'current_branch_id';

    public function __construct(private readonly Session $session) {}

    /** @return Collection<int, Branch> active branches the user can switch to */
    public function available(User $user): Collection
    {
        return Branch::query()->accessibleBy($user)->active()->orderBy('name')->get(['id', 'code', 'name']);
    }

    public function currentId(User $user): ?int
    {
        $available = array_values(array_map('intval', $this->available($user)->pluck('id')->all()));
        $stored = $this->session->get(self::SESSION_KEY);

        if ($stored === 'all' && $user->canAccessAllBranches()) {
            return null;
        }
        if (is_int($stored) && in_array($stored, $available, true)) {
            return $stored;
        }

        $fallback = $this->fallback($user, $available);
        $this->session->put(self::SESSION_KEY, $fallback ?? 'all');

        return $fallback;
    }

    public function current(User $user): ?Branch
    {
        $id = $this->currentId($user);

        return $id ? Branch::find($id) : null;
    }

    /** @throws AuthorizationException */
    public function switch(User $user, ?int $branchId): void
    {
        if ($branchId === null) {
            abort_unless($user->canAccessAllBranches(), 403);
            $this->session->put(self::SESSION_KEY, 'all');

            return;
        }

        abort_unless($this->available($user)->contains('id', $branchId), 404);
        $this->session->put(self::SESSION_KEY, $branchId);
    }

    /** @param list<int> $available */
    private function fallback(User $user, array $available): ?int
    {
        if ($user->default_branch_id && in_array($user->default_branch_id, $available, true)) {
            return $user->default_branch_id;
        }

        $primary = $user->branches()->wherePivot('is_primary', true)->value('branches.id');
        if ($primary && in_array((int) $primary, $available, true)) {
            return (int) $primary;
        }

        if ($user->canAccessAllBranches()) {
            return null;
        }

        return $available[0] ?? null;
    }
}
