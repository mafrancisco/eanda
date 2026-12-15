<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RoleRequest;
use App\Services\AuditLogger;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): Response
    {
        $this->authorize('roles.manage');

        $roles = Role::query()->withCount(['users', 'permissions'])->orderBy('id')->get()
            ->map(fn (Role $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'users_count' => $r->users_count,
                'permissions_count' => $r->permissions_count,
                'is_system' => in_array($r->name, RoleName::values(), true),
            ]);

        return Inertia::render('admin/roles/Index', ['roles' => $roles]);
    }

    public function create(): Response
    {
        $this->authorize('roles.manage');

        return Inertia::render('admin/roles/Form', ['role' => null, 'catalog' => Permissions::catalog()]);
    }

    public function store(RoleRequest $request): RedirectResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($data) {
            /** @var Role $role */
            $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);
            $role->syncPermissions($data['permissions']);
            $this->audit->record('role.created', $role, [], ['name' => $role->name, 'permissions' => $data['permissions']]);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role created.')]);

        return to_route('admin.roles.index');
    }

    public function edit(Role $role): Response
    {
        $this->authorize('roles.manage');

        return Inertia::render('admin/roles/Form', [
            'role' => [
                'id' => $role->id,
                'name' => $role->name,
                'permissions' => $role->permissions()->pluck('name'),
                'is_system' => in_array($role->name, RoleName::values(), true),
                'is_locked' => $role->name === RoleName::SuperAdmin->value,
            ],
            'catalog' => Permissions::catalog(),
        ]);
    }

    public function update(RoleRequest $request, Role $role): RedirectResponse
    {
        $data = $request->validated();

        if ($role->name === RoleName::SuperAdmin->value) {
            return back()->withErrors(['permissions' => __('The Super Administrator role always has every permission.')]);
        }
        if (in_array($role->name, RoleName::values(), true) && $data['name'] !== $role->name) {
            return back()->withErrors(['name' => __('System roles cannot be renamed.')]);
        }

        DB::transaction(function () use ($role, $data) {
            $old = ['name' => $role->name, 'permissions' => $role->permissions()->pluck('name')->sort()->values()->all()];
            $role->update(['name' => $data['name']]);
            $role->syncPermissions($data['permissions']);
            $permissions = array_values((array) $data['permissions']);
            sort($permissions);
            $new = ['name' => $role->name, 'permissions' => $permissions];

            if ($old !== $new) {
                $this->audit->record('role.updated', $role, $old, $new);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role saved.')]);

        return to_route('admin.roles.index');
    }

    public function destroy(Role $role): RedirectResponse
    {
        $this->authorize('roles.manage');

        if (in_array($role->name, RoleName::values(), true)) {
            return back()->withErrors(['role' => __('System roles cannot be deleted.')]);
        }
        if ($role->users()->exists()) {
            return back()->withErrors(['role' => __('Reassign the users of this role before deleting it.')]);
        }

        DB::transaction(function () use ($role) {
            $this->audit->record('role.deleted', $role, ['name' => $role->name, 'permissions' => $role->permissions()->pluck('name')->all()]);
            $role->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role deleted.')]);

        return to_route('admin.roles.index');
    }
}
