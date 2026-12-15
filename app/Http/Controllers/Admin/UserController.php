<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserRequest;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', User::class);
        $actor = $request->user();

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', Rule::in($actor->accessibleBranchIds())],
            'role' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
        ]);

        $users = User::query()
            ->with(['roles:id,name', 'branches:id,code,name'])
            ->when(! $actor->canAccessAllBranches(), fn ($q) => $q->where(fn ($q) => $q
                ->whereKey($actor->id)
                ->orWhereHas('branches', fn ($b) => $b->whereIn('branches.id', $actor->accessibleBranchIds()))))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$s}%")->orWhere('username', 'like', "%{$s}%")
                ->orWhere('email', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->whereHas('branches', fn ($b) => $b->where('branches.id', $id)))
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->role($role))
            ->when(($filters['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'phone' => $u->phone,
                'role' => $u->getRoleNames()->first(),
                'branches' => $u->branches->map->only(['id', 'code', 'name'])->values(),
                'is_active' => $u->is_active,
                'last_login_at' => $u->last_login_at?->toIso8601String(),
                'can' => [
                    'edit' => $actor->can('update', $u),
                    'administer' => $actor->can('administer', $u),
                ],
            ]);

        return Inertia::render('admin/users/Index', [
            'users' => $users,
            'filters' => $filters,
            'branches' => $this->users->assignableBranches($actor)->map->only(['id', 'code', 'name'])->values(),
            'roles' => Role::query()->orderBy('id')->pluck('name'),
            'can' => ['create' => $actor->can('create', User::class)],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', User::class);

        return Inertia::render('admin/users/Form', $this->formProps($request->user(), null));
    }

    public function store(UserRequest $request): RedirectResponse
    {
        [$user, $password] = $this->users->create($request->user(), $request->validated());

        Inertia::flash('temporaryPassword', ['username' => $user->username, 'password' => $password]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account for :name created.', ['name' => $user->name])]);

        return to_route('admin.users.index');
    }

    public function edit(Request $request, User $user): Response
    {
        $this->authorize('update', $user);

        return Inertia::render('admin/users/Form', $this->formProps($request->user(), $user));
    }

    public function update(UserRequest $request, User $user): RedirectResponse
    {
        $this->users->update($request->user(), $user, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account saved.')]);

        return to_route('admin.users.index');
    }

    public function status(Request $request, User $user): RedirectResponse
    {
        $this->authorize('administer', $user);
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->users->setActive($user, (bool) $data['is_active'], $data['reason'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['is_active'] ? __('Account activated.') : __('Account deactivated and signed out.')]);

        return back();
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $this->authorize('administer', $user);

        $password = $this->users->resetPassword($user);

        Inertia::flash('temporaryPassword', ['username' => $user->username, 'password' => $password]);

        return back();
    }

    /** @return array<string, mixed> */
    private function formProps(User $actor, ?User $user): array
    {
        $user?->load(['roles:id,name', 'branches:id']);

        return [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->getRoleNames()->first(),
                'branch_ids' => $user->branches->pluck('id'),
                'primary_branch_id' => $user->branches->firstWhere('pivot.is_primary', true)->id ?? $user->default_branch_id,
                'is_active' => $user->is_active,
                'is_self' => $actor->is($user),
            ] : null,
            'roles' => $this->users->assignableRoles($actor)->pluck('name'),
            'branches' => $this->users->assignableBranches($actor)->map->only(['id', 'code', 'name'])->values(),
        ];
    }
}
