<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Models\User;
use App\Services\BranchContext;
use App\Support\NotificationItem;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Shared props. Never include secrets: only what the layout needs.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'two_factor_enabled' => $user->two_factor_confirmed_at !== null,
                    'role' => $user->getRoleNames()->first(),
                    'permissions' => $user->getAllPermissions()->pluck('name')->values(),
                ] : null,
            ],
            'organization' => fn () => $user ? [
                'name' => $user->organization->name,
                'logo_url' => $user->organization->logoUrl(),
                'currency' => $user->organization->currency,
                'timezone' => $user->organization->timezone,
            ] : null,
            // Lazy, so the 60 second poll can reload just this prop.
            // Public: shown on the login screen, so it holds only the business name and logo.
            'branding' => fn () => $this->branding($user),
            'notifications' => fn () => $user ? [
                'unread_count' => $user->unreadNotifications()->count(),
                'recent' => $user->notifications()->limit(8)->get()->map(fn ($n) => NotificationItem::make($n))->values(),
            ] : null,
            'branchContext' => fn () => $user ? $this->branchContext($user) : null,
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * The signed-in user's business, or for guests the first one (this system runs one business).
     *
     * @return array{name: string, logo_url: string|null}
     */
    private function branding(?User $user): array
    {
        $organization = $user !== null
            ? $user->organization
            : Organization::query()->withoutGlobalScopes()->orderBy('id')->first();

        if (! $organization instanceof Organization) {
            return ['name' => (string) config('app.name'), 'logo_url' => null];
        }

        return ['name' => $organization->name, 'logo_url' => $organization->logoUrl()];
    }

    /** @return array<string, mixed> */
    private function branchContext(User $user): array
    {
        $context = app(BranchContext::class);

        return [
            'current_id' => $context->currentId($user),
            'can_view_all' => $user->canAccessAllBranches(),
            'available' => $context->available($user)->map->only(['id', 'code', 'name'])->values(),
        ];
    }
}
