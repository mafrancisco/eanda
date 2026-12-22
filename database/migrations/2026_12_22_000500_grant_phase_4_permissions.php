<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase 4 (inventory, purchasing, sales and cash) added permissions. The permission seeder gives a
 * role its defaults only when it creates the role, so a shop that already has its roles would never
 * receive them. This gives each existing system role the Phase 4 permissions it holds by default.
 * It only adds. It never takes a permission away, so edits made in the role editor stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $catalog = Permissions::catalog();
        $names = array_keys([...$catalog['Inventory'], ...$catalog['Suppliers and purchasing'], ...$catalog['Sales and cash']]);

        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }

        foreach (Permissions::roleDefaults() as $roleName => $defaults) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();

            // A fresh install has no roles yet. The seeder creates them with everything.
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
