<?php

use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(fn () => $this->s = scenario());

it('gives existing roles the dashboard and report permissions they hold by default', function () {
    $phase5 = ['dashboard.central', 'dashboard.branch', 'reports.financial', 'reports.repairs', 'reports.inventory', 'reports.export', 'reports.profit'];
    foreach (['Business Owner', 'Branch Manager', 'Cashier', 'Inventory Staff', 'Technician'] as $name) {
        Role::findByName($name)->revokePermissionTo($phase5);
    }
    Role::findByName('Cashier')->givePermissionTo('audit.view');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $migration = require base_path('database/migrations/2026_12_23_000100_grant_phase_5_permissions.php');
    $migration->up();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $can = fn (string $role, string $permission) => Role::findByName($role)->fresh()->hasPermissionTo($permission);
    expect($can('Business Owner', 'dashboard.central'))->toBeTrue()->and($can('Business Owner', 'reports.profit'))->toBeTrue()
        ->and($can('Branch Manager', 'dashboard.branch'))->toBeTrue()->and($can('Branch Manager', 'reports.profit'))->toBeTrue()
        ->and($can('Branch Manager', 'dashboard.central'))->toBeFalse()
        ->and($can('Technician', 'reports.repairs'))->toBeTrue()->and($can('Technician', 'reports.financial'))->toBeFalse()
        ->and($can('Inventory Staff', 'reports.inventory'))->toBeTrue()->and($can('Inventory Staff', 'reports.export'))->toBeTrue()
        ->and($can('Cashier', 'reports.financial'))->toBeFalse()
        // Nothing an owner added by hand is touched.
        ->and($can('Cashier', 'audit.view'))->toBeTrue();
});
