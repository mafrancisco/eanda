<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase 5 (dashboards and reports) added permissions. Like the Phase 4 migration, this gives each
 * existing system role the new permissions it holds by default. It only adds, never removes.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $names = array_keys(Permissions::catalog()['Dashboards and reports']);
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }

        foreach (Permissions::roleDefaults() as $roleName => $defaults) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
            if ($role !== null) {
                $role->givePermissionTo(array_values(array_intersect($defaults, $names)));
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Permissions are never taken back. Edit roles in Roles & Permissions instead.
    }
};
