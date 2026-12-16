<?php

namespace App\Enums;

/**
 * Why stock was changed outside a purchase or transfer. Reasons that only remove or return stock
 * by someone trusted with it post at once. Reasons that change what the books say about missing
 * or found stock wait for a manager.
 */
enum AdjustmentReason: string
{
    case InternalUse = 'internal_use';
    case Damaged = 'damaged';
    case SupplierReturn = 'supplier_return';
    case CustomerReturn = 'customer_return';
    case Lost = 'lost';
    case Found = 'found';
    case Correction = 'correction';

    public function label(): string
    {
        return match ($this) {
            self::InternalUse => 'Used internally',
            self::Damaged => 'Damaged',
            self::SupplierReturn => 'Returned to supplier',
            self::CustomerReturn => 'Customer return to stock',
            self::Lost => 'Lost or missing',
            self::Found => 'Found',
            self::Correction => 'Correction',
        };
    }

    /** -1 removes stock, 1 adds stock, 0 lets each line say (a correction). */
    public function direction(): int
    {
        return match ($this) {
            self::InternalUse, self::Damaged, self::SupplierReturn, self::Lost => -1,
            self::CustomerReturn, self::Found => 1,
            self::Correction => 0,
        };
    }

    public function requiresApproval(): bool
    {
        return in_array($this, [self::Lost, self::Found, self::Correction], true);
    }

    /** The permission needed to record this reason. */
    public function permission(): string
    {
        return match ($this) {
            self::InternalUse, self::Damaged, self::SupplierReturn => 'inventory.issue',
            self::CustomerReturn => 'inventory.receive',
            self::Lost, self::Found, self::Correction => 'inventory.adjust',
        };
    }

    /** The ledger type for a line that adds (quantity above zero) or removes stock. */
    public function movementType(int $quantity): MovementType
    {
        return match ($this) {
            self::InternalUse => MovementType::Issue,
            self::Damaged => MovementType::Damaged,
            self::SupplierReturn => MovementType::ReturnOut,
            self::CustomerReturn => MovementType::ReturnIn,
            self::Lost => MovementType::AdjustmentLoss,
            self::Found => MovementType::AdjustmentGain,
            self::Correction => $quantity > 0 ? MovementType::AdjustmentGain : MovementType::AdjustmentLoss,
        };
    }
}
