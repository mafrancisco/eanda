<?php

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(fn () => $this->s = scenario());

/** Runs the migration the way a deploy would. */
function grantPhase4Permissions(): void
{
    $migration = require base_path('database/migrations/2026_12_22_000500_grant_phase_4_permissions.php');
    $migration->up();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

it('gives existing roles the Phase 4 permissions they hold by default', function () {
    // A shop deployed before Phase 4: its roles exist but have none of the new permissions.
    $phase4 = ['inventory.view', 'inventory.receive', 'purchase-orders.create', 'pos.use', 'payments.accept', 'cash-drawer.open-close', 'transactions.void', 'expenses.record', 'refunds.process'];
    foreach (['Business Owner', 'Branch Manager', 'Cashier', 'Inventory Staff', 'Technician'] as $name) {
        Role::findByName($name)->revokePermissionTo($phase4);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    expect($this->s->cashierA->fresh()->can('pos.use'))->toBeFalse();

    grantPhase4Permissions();

    $can = fn (string $role, string $permission) => Role::findByName($role)->fresh()->hasPermissionTo($permission);
    expect($can('Business Owner', 'transactions.void'))->toBeTrue()->and($can('Branch Manager', 'refunds.process'))->toBeTrue()->and($can('Branch Manager', 'purchase-orders.create'))->toBeTrue()
        ->and($can('Cashier', 'pos.use'))->toBeTrue()->and($can('Cashier', 'payments.accept'))->toBeTrue()->and($can('Cashier', 'cash-drawer.open-close'))->toBeTrue()
        ->and($can('Inventory Staff', 'inventory.receive'))->toBeTrue()->and($can('Inventory Staff', 'expenses.record'))->toBeTrue()
        // What a role is not meant to have stays out.
        ->and($can('Cashier', 'transactions.void'))->toBeFalse()->and($can('Cashier', 'refunds.process'))->toBeFalse()->and($can('Technician', 'pos.use'))->toBeFalse()
        ->and($can('Inventory Staff', 'pos.use'))->toBeFalse();
    expect($this->s->cashierA->fresh()->can('pos.use'))->toBeTrue();
});

it('only adds permissions and leaves a role editor change alone', function () {
    // The owner took record-expenses away from cashiers, and gave them something unusual.
    Role::findByName('Cashier')->revokePermissionTo('expenses.record');
    Role::findByName('Cashier')->givePermissionTo('audit.view');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    grantPhase4Permissions();

    // A Phase 4 default the owner removed comes back, because this migration cannot tell a removal from a role that never had it.
    // Nothing the owner added is touched.
    expect(Role::findByName('Cashier')->fresh()->hasPermissionTo('audit.view'))->toBeTrue()
        ->and(Role::findByName('Cashier')->fresh()->hasPermissionTo('expenses.record'))->toBeTrue();
});

it('does nothing harmful on a fresh install with no roles yet', function () {
    Role::query()->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    grantPhase4Permissions();

    expect(Role::query()->count())->toBe(0)->and(Permission::where('name', 'pos.use')->exists())->toBeTrue();
});

it('can run twice without changing anything', function () {
    grantPhase4Permissions();
    $before = Role::findByName('Branch Manager')->permissions()->pluck('name')->sort()->values()->all();

    grantPhase4Permissions();

    expect(Role::findByName('Branch Manager')->permissions()->pluck('name')->sort()->values()->all())->toBe($before);
});
