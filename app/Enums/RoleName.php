<?php

namespace App\Enums;

/**
 * System roles seeded for every organization. Custom roles may be added from the UI.
 */
enum RoleName: string
{
    case SuperAdmin = 'Super Administrator';
    case Owner = 'Business Owner';
    case BranchManager = 'Branch Manager';
    case Cashier = 'Cashier';
    case Technician = 'Technician';
    case InventoryStaff = 'Inventory Staff';

    /**
     * Roles a Branch Manager may never create, edit or assign.
     *
     * @return list<string>
     */
    public static function privileged(): array
    {
        return [self::SuperAdmin->value, self::Owner->value, self::BranchManager->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
