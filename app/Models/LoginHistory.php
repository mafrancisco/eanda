<?php

namespace App\Models;

use App\Enums\LoginStatus;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only login attempt record.
 *
 * @property LoginStatus $status
 * @property Carbon|null $created_at
 */
class LoginHistory extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $fillable = ['organization_id', 'user_id', 'username_attempted', 'status', 'ip_address', 'user_agent'];

    protected function casts(): array
    {
        return [
            'status' => LoginStatus::class,
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Login history is append-only.'));
        static::deleting(fn () => throw new LogicException('Login history is append-only.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
