<?php

/**
 * Phase 6 (task 6.3). The role defaults in code must match the matrix in docs/03-roles-permissions.md,
 * read from the document itself, so a change to either one without the other fails here.
 */

use App\Enums\RoleName;
use App\Support\Permissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\Models\Role;

/** Rows of the matrix that describe behaviour rather than a stored permission, and what covers them instead. */
const MATRIX_NOT_PERMISSIONS = [
    'dashboard.cashier' => 'The landing page picks the role view from pos.use, repairs.work-status and inventory.receive.',
    'dashboard.technician' => 'As above.',
    'dashboard.inventory' => 'As above.',
    'notifications.view' => 'Every signed-in user sees their own notifications.',
    'notifications.preferences' => 'Every signed-in user sets their own preferences.',
    'settings.payment-methods' => 'Covered by organization.manage.',
    'settings.tax' => 'Covered by organization.manage.',
    'settings.discounts' => 'Covered by organization.manage.',
    'settings.statuses' => 'Covered by organization.manage.',
    'settings.categories' => 'Covered by organization.manage.',
];

/**
 * The matrix as permission => [role => granted]. A cell that is empty or starts with "-" means not granted;
 * anything else (A, B, O, yes, own, a note) means granted. "customers.create / update" names two permissions.
 *
 * @return array<string, array<string, bool>>
 */
function documentedMatrix(): array
{
    $roles = [RoleName::SuperAdmin, RoleName::Owner, RoleName::BranchManager, RoleName::Cashier, RoleName::Technician, RoleName::InventoryStaff];
    $matrix = [];

    foreach (file(base_path('docs/03-roles-permissions.md')) as $line) {
        $cells = array_map('trim', explode('|', trim($line, "| \n")));
        if (count($cells) !== 7 || preg_match('/^([a-z][a-z0-9-]*)\.([a-z0-9-]+(?:\s*\/\s*[a-z0-9-]+)*)/', $cells[0], $m) !== 1) {
            continue;
        }
        foreach (preg_split('/\s*\/\s*/', $m[2]) as $action) {
            foreach ($roles as $i => $role) {
                $cell = $cells[$i + 1];
                $matrix["{$m[1]}.{$action}"][$role->value] = $cell !== '' && ! str_starts_with($cell, '-');
            }
        }
    }

    return $matrix;
}

it('documents every permission in the catalog, and nothing that is not one', function () {
    $documented = array_keys(documentedMatrix());

    expect(array_values(array_diff(Permissions::all(), $documented)))->toBe([], 'Permissions missing from docs/03')
        ->and(array_values(array_diff($documented, Permissions::all(), array_keys(MATRIX_NOT_PERMISSIONS))))->toBe([], 'Rows in docs/03 that are not permissions');
});

it('gives every role exactly the permissions the matrix documents', function () {
    $defaults = Permissions::roleDefaults();
    $wrong = [];

    foreach (documentedMatrix() as $permission => $roles) {
        if (array_key_exists($permission, MATRIX_NOT_PERMISSIONS)) {
            continue;
        }
        foreach ($roles as $role => $granted) {
            if (in_array($permission, $defaults[$role], true) !== $granted) {
                $wrong[] = "{$role} ".($granted ? 'lacks' : 'should not have')." {$permission}";
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('seeds the roles with exactly those defaults', function () {
    (new RolesAndPermissionsSeeder)->run();

    foreach (Permissions::roleDefaults() as $role => $permissions) {
        $seeded = Role::findByName($role)->permissions->pluck('name')->sort()->values()->all();
        expect($seeded)->toBe(collect($permissions)->sort()->values()->all(), "{$role} seeded differently");
    }
});
