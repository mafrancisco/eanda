<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Restricts queries to branches the authenticated user may access.
 * Combine with BelongsToOrganization.
 *
 * @mixin Model
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope('branch', function (Builder $query): void {
            $guard = Auth::guard();

            if (! $guard->hasUser()) {
                return;
            }

            /** @var User $user */
            $user = $guard->user();

            if (! $user->canAccessAllBranches()) {
                $query->whereIn($query->qualifyColumn('branch_id'), $user->accessibleBranchIds());
            }
        });
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
