<?php

namespace App\Enums;

enum DocumentType: string
{
    case RepairJob = 'repair_job';
    case Transaction = 'transaction';
    case Payment = 'payment';
    case Refund = 'refund';
    case PurchaseOrder = 'purchase_order';
    case Transfer = 'transfer';
    case StockCount = 'stock_count';
    case Adjustment = 'adjustment';
    case Receiving = 'receiving';
    case Expense = 'expense';
    case Customer = 'customer';

    /** Short code used inside the printed number. */
    public function prefix(): string
    {
        return match ($this) {
            self::RepairJob => 'RJ',
            self::Transaction => 'TX',
            self::Payment => 'PY',
            self::Refund => 'RF',
            self::PurchaseOrder => 'PO',
            self::Transfer => 'TR',
            self::StockCount => 'SC',
            self::Adjustment => 'AD',
            self::Receiving => 'RC',
            self::Expense => 'EX',
            self::Customer => 'C',
        };
    }

    /** Digits in the running number. */
    public function width(): int
    {
        return match ($this) {
            self::Transaction, self::Payment => 5,
            self::Customer => 6,
            default => 4,
        };
    }

    /** Whether numbering restarts every day, or runs for the life of the organization. */
    public function isDaily(): bool
    {
        return $this !== self::Customer;
    }

    /** Whether the number is counted per branch. Customers are organization-wide. */
    public function isPerBranch(): bool
    {
        return $this !== self::Customer;
    }
}
