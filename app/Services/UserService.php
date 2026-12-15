<?php

namespace App\Services;

use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class UserService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return Collection<int, Role> */
    public function assignableRoles(User $actor): Collection
    {
        $query = Role::query()->orderBy('id');

        if (! $actor->hasRole(RoleName::SuperAdmin->value)) {
            $query->where('name', '!=', RoleName::SuperAdmin->value);
        }
        if (! $actor->canAccessAllBranches()) {
            // Branch-level admins may only hand out the standard staff roles.
            $query->whereIn('name', [RoleName::Cashier->value, RoleName::Technician->value, RoleName::InventoryStaff->value]);
        }

        return $query->get();
    }

    /** @return Collection<int, Branch> */
    public function assignableBranches(User $actor): Collection
    {
        $query = Branch::query()->active()->orderBy('name');

        if (! $actor->can('users.assign-branches')) {
            $query->accessibleBy($actor);
        }

        return $query->get(['id', 'code', 'name']);
    }

    /**
     * @param  array<string, mixed>  $data  validated UserRequest data
     * @return array{0: User, 1: string} the user and the temporary password
     */
    public function create(User $actor, array $data): array
    {
        $password = $this->temporaryPassword();

        $user = DB::transaction(function () use ($actor, $data, $password) {
            $user = new User;
            $user->forceFill([
                'organization_id' => $actor->organization_id,
                'name' => $data['name'],
                'username' => Str::lower($data['username']),
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'password' => $password,
                'is_active' => true,
                'must_change_password' => true,
                'default_branch_id' => $data['primary_branch_id'],
            ])->save();

            $this->syncAccess($user, $data['role'], array_values(array_map('intval', $data['branch_ids'])), (int) $data['primary_branch_id']);

            return $user;
        });

        return [$user, $password];
    }

    /** @param array<string, mixed> $data validated UserRequest data */
    public function update(User $actor, User $user, array $data): void
    {
        DB::transaction(function () use ($actor, $user, $data) {
            $user->update([
                'name' => $data['name'],
                'username' => Str::lower($data['username']),
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'default_branch_id' => $data['primary_branch_id'],
            ]);

            // Your own role cannot be changed, so you cannot lock yourself out.
            $role = $actor->is($user) ? $user->getRoleNames()->first() : $data['role'];
            $this->syncAccess($user, $role, array_values(array_map('intval', $data['branch_ids'])), (int) $data['primary_branch_id']);
        });
    }

    public function setActive(User $user, bool $active, ?string $reason = null): void
    {
        DB::transaction(function () use ($user, $active, $reason) {
            $user->forceFill(['is_active' => $active])->save();
            $this->audit->record($active ? 'user.activated' : 'user.deactivated', $user, reason: $reason);

            if (! $active) {
                $this->endSessions($user);
            }
        });
    }

    /** @return string the new temporary password, shown once */
    public function resetPassword(User $user): string
    {
        $password = $this->temporaryPassword();

        DB::transaction(function () use ($user, $password) {
            $user->forceFill(['password' => $password, 'must_change_password' => true])->save();
            $this->audit->record('user.password_reset', $user);
            $this->endSessions($user);
        });

        return $password;
    }

    public function endSessions(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }

    /** @param list<int> $branchIds */
    private function syncAccess(User $user, ?string $role, array $branchIds, int $primaryBranchId): void
    {
        $oldRoles = $user->getRoleNames()->all();
        $oldBranches = $user->branches()->withoutGlobalScopes()->pluck('branches.id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($role !== null) {
            $user->syncRoles([$role]);
        }

        $pivot = collect($branchIds)->mapWithKeys(fn ($id) => [(int) $id => ['is_primary' => (int) $id === $primaryBranchId]])->all();
        $user->branches()->sync($pivot);
        $user->flushBranchCache();

        $newRoles = $user->getRoleNames()->all();
        $newBranches = collect($branchIds)->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($oldRoles !== $newRoles) {
            $this->audit->record('user.roles_changed', $user, ['roles' => $oldRoles], ['roles' => $newRoles]);
        }
        if ($oldBranches !== $newBranches) {
            $this->audit->record('user.branches_changed', $user, ['branch_ids' => $oldBranches], ['branch_ids' => $newBranches]);
        }
    }

    private function temporaryPassword(): string
    {
        // Readable: no ambiguous characters. Long enough for the production password rule.
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $body = '';
        for ($i = 0; $i < 10; $i++) {
            $body .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $body.'-'.random_int(10, 99).'#';
    }
}
