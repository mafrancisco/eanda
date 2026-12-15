<?php

namespace Database\Seeders;

use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Demo organization, three branches and one account per role per branch.
 * Every demo password is "password". Never run in production.
 */
class DemoFoundationSeeder extends Seeder
{
    public function run(SettingsService $settings): void
    {
        $organization = Organization::create([
            'name' => 'FixPoint Mobile Repair',
            'legal_name' => 'FixPoint Mobile Repair Services',
            'address' => '1234 Rizal Avenue, Santa Cruz, Manila',
            'phone' => '(02) 8123 4567',
            'email' => 'hello@fixpoint.test',
            'website' => 'https://fixpoint.test',
            'registration_info' => ['tin' => '123-456-789-000', 'business_permit' => 'BP-2026-00123', 'dti_sec' => 'DTI-1234567'],
            'currency' => 'PHP',
            'timezone' => 'Asia/Manila',
        ]);

        $superAdmin = $this->user($organization, 'Sofia Reyes', 'superadmin', RoleName::SuperAdmin);
        // Subsequent records are created as the super admin so audit entries have an actor.
        Auth::guard()->setUser($superAdmin);

        $settings->update($organization, 'receipt', [
            'header' => 'Your trusted phone repair partner',
            'footer' => 'Thank you! Keep this receipt for warranty claims.',
            'terms' => 'Devices unclaimed after 60 days are subject to storage fees.',
        ]);

        $branchData = [
            ['MNL', 'Manila Main', '1234 Rizal Avenue, Santa Cruz, Manila', '0917 100 0001'],
            ['QC', 'Quezon City', '88 Tomas Morato Avenue, Quezon City', '0917 100 0002'],
            ['MKT', 'Makati', 'G/F Glorietta 3, Ayala Center, Makati', '0917 100 0003'],
        ];

        $branches = collect($branchData)->map(fn ($b) => Branch::create([
            'code' => $b[0], 'name' => $b[1], 'address' => $b[2], 'phone' => $b[3],
            'email' => strtolower($b[0]).'@fixpoint.test',
            'operating_hours' => $settings->get($organization, 'operations.operating_hours'),
        ]));

        $this->attach($superAdmin, $branches, $branches[0]);
        $owner = $this->user($organization, 'Ramon Dela Cruz', 'owner', RoleName::Owner);
        $this->attach($owner, $branches, $branches[0]);

        $people = [
            'MNL' => ['Carlo Santos', 'Ana Villanueva', 'Mark Bautista', 'Joy Mendoza'],
            'QC' => ['Paolo Garcia', 'Liza Ramos', 'Jun Navarro', 'Bea Torres'],
            'MKT' => ['Miguel Flores', 'Kristine Aquino', 'Jerome Castillo', 'Nina Domingo'],
        ];
        $roles = [RoleName::BranchManager, RoleName::Cashier, RoleName::Technician, RoleName::InventoryStaff];
        $prefixes = ['manager', 'cashier', 'tech', 'inventory'];

        foreach ($branches as $branch) {
            foreach ($people[$branch->code] as $i => $name) {
                $user = $this->user($organization, $name, $prefixes[$i].'.'.strtolower($branch->code), $roles[$i]);
                $this->attach($user, collect([$branch]), $branch);

                if ($roles[$i] === RoleName::BranchManager) {
                    $branch->update(['manager_id' => $user->id]);
                }
            }
        }

        // A second technician in Manila who also covers Quezon City.
        $floater = $this->user($organization, 'Leo Pascual', 'tech2.mnl', RoleName::Technician);
        $this->attach($floater, $branches->take(2), $branches[0]);

        // An inactive account, to demonstrate the blocked login.
        $inactive = $this->user($organization, 'Former Cashier', 'former.cashier', RoleName::Cashier);
        $this->attach($inactive, collect([$branches[1]]), $branches[1]);
        $inactive->forceFill(['is_active' => false])->save();

        Auth::guard()->forgetUser();
    }

    private function user(Organization $organization, string $name, string $username, RoleName $role): User
    {
        $user = new User;
        $user->forceFill([
            'organization_id' => $organization->id,
            'name' => $name,
            'username' => $username,
            'email' => $username.'@fixpoint.test',
            'phone' => '09'.fake()->numerify('#########'),
            'password' => 'password',
            'is_active' => true,
        ])->save();
        $user->assignRole($role->value);

        return $user;
    }

    /** @param Collection<int, Branch> $branches */
    private function attach(User $user, $branches, Branch $primary): void
    {
        $user->branches()->sync($branches->mapWithKeys(fn (Branch $b) => [$b->id => ['is_primary' => $b->is($primary)]])->all());
        $user->forceFill(['default_branch_id' => $primary->id])->saveQuietly();
    }
}
