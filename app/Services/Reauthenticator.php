<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Proves that a person with a given permission is present. A void, a refund or a discount over the
 * cashier limit needs the approver's own username and password, typed at the moment of approval.
 * Wrong answers are limited and audited. The error never says which part was wrong.
 */
class Reauthenticator
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  string|null  $username  blank means the acting user approves their own action
     * @param  string  $field  the form field that receives the error
     */
    public function approver(User $actor, ?string $username, ?string $password, string $permission, int $branchId, string $field = 'authorization'): User
    {
        $key = 'reauth:'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([$field => __('Too many attempts. Wait a minute and try again.')]);
        }

        $username = trim((string) $username);
        $approver = $username === '' || $username === $actor->username
            ? $actor
            : User::query()->where('username', $username)->where('is_active', true)->first();

        $valid = $approver !== null
            && filled($password)
            && Hash::check((string) $password, $approver->password)
            && $approver->organization_id === $actor->organization_id
            && $approver->can($permission)
            && $approver->canAccessBranch($branchId);

        if (! $valid) {
            RateLimiter::hit($key, 60);
            $this->audit->record('authorization.failed', $approver ?? $actor, [], ['permission' => $permission], branchId: $branchId, actor: $actor);

            throw ValidationException::withMessages([$field => __('Those approval details were not accepted.')]);
        }

        RateLimiter::clear($key);

        return $approver;
    }
}
