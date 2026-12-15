<?php

namespace App\Listeners;

use App\Enums\LoginStatus;
use App\Models\LoginHistory;
use App\Models\User;
use App\Services\BranchContext;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Laravel\Fortify\Fortify;

/** Writes login_histories rows for every authentication event (auto-discovered). */
class RecordLoginActivity
{
    public const FAILURE_REASON = 'login_failure_reason';

    public function handleLogin(Login $event): void
    {
        /** @var User $user */
        $user = $event->user;
        $this->write($user, $user->username, LoginStatus::Success);

        User::withoutGlobalScopes()->whereKey($user->id)->toBase()->update([
            'last_login_at' => now(),
            'last_login_ip' => request()->ip(),
        ]);
        session()->forget(BranchContext::SESSION_KEY);
    }

    public function handleFailed(Failed $event): void
    {
        $username = (string) ($event->credentials[Fortify::username()] ?? '');
        $user = $event->user instanceof User ? $event->user : User::withoutGlobalScopes()->where('username', strtolower($username))->first();
        $status = request()->attributes->get(self::FAILURE_REASON, LoginStatus::Failed);

        $this->write($user, $username, $status);
    }

    public function handleLockout(Lockout $event): void
    {
        $username = (string) $event->request->input(Fortify::username());
        $user = User::withoutGlobalScopes()->where('username', strtolower($username))->first();

        $this->write($user, $username, LoginStatus::LockedOut);
    }

    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            $this->write($event->user, $event->user->username, LoginStatus::Logout);
        }
    }

    private function write(?User $user, string $username, LoginStatus $status): void
    {
        LoginHistory::withoutGlobalScopes()->create([
            'organization_id' => $user?->organization_id,
            'user_id' => $user?->id,
            'username_attempted' => substr($username, 0, 100),
            'status' => $status,
            'ip_address' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 512),
        ]);
    }
}
