<?php

use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
// Concurrency tests need committed data visible to child processes.
pest()->extend(TestCase::class)->use(DatabaseTruncation::class)->in('Concurrency');

/**
 * A seeded organization with two branches (A and B) and one user per role.
 * Owner and Super Admin are assigned to branch A only but can access all branches.
 *
 * @return object{organization: Organization, a: Branch, b: Branch, superAdmin: User, owner: User, managerA: User, managerB: User, cashierA: User, cashierB: User, technicianA: User, inventoryA: User}
 */
function scenario(): object
{
    (new RolesAndPermissionsSeeder)->run();

    $organization = Organization::factory()->create();
    $a = Branch::factory()->for($organization)->create(['code' => 'AAA', 'name' => 'Alpha']);
    $b = Branch::factory()->for($organization)->create(['code' => 'BBB', 'name' => 'Bravo']);

    $make = fn (Branch $branch, RoleName $role) => User::factory()->forBranch($branch, $role->value)->create();

    return (object) [
        'organization' => $organization,
        'a' => $a,
        'b' => $b,
        'superAdmin' => $make($a, RoleName::SuperAdmin),
        'owner' => $make($a, RoleName::Owner),
        'managerA' => $make($a, RoleName::BranchManager),
        'managerB' => $make($b, RoleName::BranchManager),
        'cashierA' => $make($a, RoleName::Cashier),
        'cashierB' => $make($b, RoleName::Cashier),
        'technicianA' => $make($a, RoleName::Technician),
        'inventoryA' => $make($a, RoleName::InventoryStaff),
    ];
}
