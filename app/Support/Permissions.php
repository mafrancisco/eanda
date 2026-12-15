<?php

namespace App\Support;

use App\Enums\RoleName;

/**
 * Catalog of permissions for modules that are implemented, and the default
 * grant per system role (see docs/03-roles-permissions.md). Permissions are
 * added here phase by phase so the role editor never shows inert options.
 */
final class Permissions
{
    public const ACCESS_ALL_BRANCHES = 'branches.access-all';

    /** @return array<string, array<string, string>> group => [permission => label] */
    public static function catalog(): array
    {
        return [
            'Organization' => [
                'organization.manage' => 'Manage business profile and system settings',
                'roles.manage' => 'Manage roles and permissions',
            ],
            'Branches' => [
                'branches.view' => 'View branch records',
                'branches.manage' => 'Create, edit, activate and deactivate branches',
                'branches.settings' => 'Edit branch contact details and branch settings',
                self::ACCESS_ALL_BRANCHES => 'Access every branch of the organization',
            ],
            'Users' => [
                'users.view' => 'View staff accounts',
                'users.manage' => 'Create, edit, activate, deactivate and reset staff accounts',
                'users.assign-branches' => 'Assign staff to any branch',
            ],
            'Monitoring' => [
                'audit.view' => 'View the audit trail',
                'login-history.view' => 'View login history',
            ],
        ];
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::catalog())));
    }

    /** @return array<string, list<string>> role => permissions */
    public static function roleDefaults(): array
    {
        $all = self::all();

        return [
            RoleName::SuperAdmin->value => $all,
            RoleName::Owner->value => array_values(array_diff($all, ['roles.manage'])),
            RoleName::BranchManager->value => [
                'branches.view', 'branches.settings',
                'users.view', 'users.manage',
                'audit.view', 'login-history.view',
            ],
            RoleName::Cashier->value => [],
            RoleName::Technician->value => [],
            RoleName::InventoryStaff->value => [],
        ];
    }
}
