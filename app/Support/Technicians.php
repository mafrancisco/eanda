<?php

namespace App\Support;

use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class Technicians
{
    /**
     * Active technicians of the branch's organization who are assigned to the branch.
     *
     * @return Builder<User>
     */
    public static function forBranch(Branch|int $branch, int $organizationId): Builder
    {
        $branchId = $branch instanceof Branch ? $branch->id : $branch;

        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->role(RoleName::Technician->value)
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $branchId));
    }
}
