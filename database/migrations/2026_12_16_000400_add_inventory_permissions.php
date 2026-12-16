<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Existing installs keep the roles they already have, so grant the inventory permissions to
 * the system roles that get them by default. On a fresh database no roles exist yet and the
 * seeder does the same job.
 */
return new class extends Migration
{
    private const MANAGER = [
        'inventory.view', 'inventory.receive', 'inventory.issue', 'inventory.adjust', 'inventory.adjust-approve', 'inventory.allow-negative',
        'inventory.count', 'inventory.count-post', 'transfers.request', 'transfers.approve', 'transfers.release', 'transfers.receive',
        'suppliers.view', 'purchase-orders.create', 'purchase-orders.approve', 'purchase-orders.receive', 'supplier-payments.record',
    ];

    private const INVENTORY_STAFF = [
        'inventory.view', 'inventory.receive', 'inventory.issue', 'inventory.adjust', 'inventory.count',
        'transfers.request', 'transfers.release', 'transfers.receive',
        'suppliers.view', 'purchase-orders.create', 'purchase-orders.receive',
    ];

    private const ALL = [...self::MANAGER, 'suppliers.manage'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::ALL as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $grants = [
            'Super Administrator' => self::ALL,
            'Business Owner' => self::ALL,
            'Branch Manager' => self::MANAGER,
            'Cashier' => ['inventory.view'],
            'Technician' => ['inventory.view'],
            'Inventory Staff' => self::INVENTORY_STAFF,
        ];

        foreach ($grants as $roleName => $permissions) {
            Role::query()->where('guard_name', 'web')->where('name', $roleName)->first()?->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::query()->where('guard_name', 'web')->whereIn('name', self::ALL)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
