<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Mutex;
use Database\Factories\BranchFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $organization_id
 * @property string $code
 * @property string $name
 * @property int|null $manager_id
 * @property array<string, mixed>|null $operating_hours
 * @property bool $is_active
 * @property int $active_staff_count only when loaded with withCount
 */
class Branch extends Model
{
    /** @use HasFactory<BranchFactory> */
    use Auditable, BelongsToOrganization, HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        // The lock rows this branch needs exist from the start, so taking them never has to create one under load.
        static::created(fn (self $model) => Mutex::prepare(...Mutex::names('branch', $model->id)));
    }

    protected $fillable = [
        'code', 'name', 'address', 'phone', 'email', 'manager_id', 'operating_hours', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'operating_hours' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot(['is_primary', 'assigned_at']);
    }

    /** @return HasMany<BranchSetting, $this> */
    public function settings(): HasMany
    {
        return $this->hasMany(BranchSetting::class);
    }

    /** @param Builder<Branch> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Branches the user may see: all in the organization, or assigned ones.
     *
     * @param  Builder<Branch>  $query
     */
    public function scopeAccessibleBy(Builder $query, User $user): void
    {
        if (! $user->canAccessAllBranches()) {
            $query->whereIn('branches.id', $user->accessibleBranchIds());
        }
    }
}
