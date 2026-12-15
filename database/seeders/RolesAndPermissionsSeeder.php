<?php

namespace Database\Seeders;

use App\Enums\RoleName;
use App\Support\Permissions;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Idempotent. Creates missing permissions and system roles. Super
 * Administrator is always re-synced to every permission. Other system
 * roles receive their defaults only when first created, so edits made in
 * the role editor survive re-seeding, unless $resetDefaults is true.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public bool $resetDefaults = false;

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Permissions::all() as $name) {
            Permission::findOrCreate($name, 'web');
        }

        foreach (Permissions::roleDefaults() as $roleName => $permissions) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
            $isNew = $role === null;
            $role ??= Role::create(['name' => $roleName, 'guard_name' => 'web']);

            if ($isNew || $this->resetDefaults || $roleName === RoleName::SuperAdmin->value) {
                $role->syncPermissions($permissions);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
