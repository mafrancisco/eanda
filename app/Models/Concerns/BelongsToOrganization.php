<?php

namespace App\Models\Concerns;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Restricts queries to the authenticated user's organization and fills
 * organization_id on create. Outside an authenticated context (console,
 * queue, login lookup) no scope is applied.
 *
 * @mixin Model
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', function (Builder $query): void {
            $organizationId = self::currentOrganizationId();

            if ($organizationId !== null) {
                $query->where($query->qualifyColumn('organization_id'), $organizationId);
            }
        });

        static::creating(function ($model): void {
            if (empty($model->organization_id) && ($organizationId = self::currentOrganizationId()) !== null) {
                $model->organization_id = $organizationId;
            }
        });
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    protected static function currentOrganizationId(): ?int
    {
        // hasUser() avoids resolving the user, which would recurse for the User model.
        $guard = Auth::guard();

        return $guard->hasUser() ? (int) $guard->user()->organization_id : null;
    }
}
