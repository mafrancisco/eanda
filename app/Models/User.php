<?php

namespace App\Models;

use App\Enums\RoleName;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Mutex;
use App\Support\Permissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property string $username
 * @property string|null $email
 * @property string|null $phone
 * @property string $password
 * @property bool $is_active
 * @property bool $must_change_password
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property int|null $default_branch_id
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, BelongsToOrganization, HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes, TwoFactorAuthenticatable;

    protected static function booted(): void
    {
        // The lock rows this user needs exist from the start, so taking them never has to create one under load.
        static::created(fn (self $model) => Mutex::prepare(...Mutex::names('user', $model->id)));
    }

    protected $fillable = ['name', 'username', 'email', 'phone', 'password', 'is_active', 'must_change_password', 'default_branch_id'];

    protected $hidden = ['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'];

    /** @var list<string> */
    protected array $auditExclude = ['last_login_at', 'last_login_ip', 'two_factor_confirmed_at'];

    /** @var list<int>|null */
    private ?array $accessibleBranchIdsCache = null;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'last_login_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<Branch, $this> */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class)->withPivot(['is_primary', 'assigned_at']);
    }

    /** @return BelongsTo<Branch, $this> */
    public function defaultBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'default_branch_id');
    }

    public function canAccessAllBranches(): bool
    {
        return $this->hasPermissionTo(Permissions::ACCESS_ALL_BRANCHES);
    }

    /**
     * Branch ids the user may access, including inactive branches so history stays reachable.
     *
     * @return list<int>
     */
    public function accessibleBranchIds(): array
    {
        if ($this->accessibleBranchIdsCache !== null) {
            return $this->accessibleBranchIdsCache;
        }

        $query = $this->canAccessAllBranches()
            ? Branch::withoutGlobalScopes()->where('organization_id', $this->organization_id)->whereNull('deleted_at')
            : $this->branches()->withoutGlobalScopes();

        return $this->accessibleBranchIdsCache = array_values($query->pluck('branches.id')->map(fn ($id) => (int) $id)->all());
    }

    public function canAccessBranch(int|Branch $branch): bool
    {
        $id = $branch instanceof Branch ? $branch->id : $branch;

        return in_array($id, $this->accessibleBranchIds(), true);
    }

    public function flushBranchCache(): void
    {
        $this->accessibleBranchIdsCache = null;
    }

    public function isPrivileged(): bool
    {
        return $this->hasAnyRole(RoleName::privileged());
    }
}
