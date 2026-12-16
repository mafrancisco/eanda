<?php

namespace App\Enums;

/** Why stock moved. Direction decides the sign of the quantity. */
enum MovementType: string
{
    case Opening = 'opening';
    case PurchaseReceipt = 'purchase_receipt';
    case Sale = 'sale';
    case RepairConsumption = 'repair_consumption';
    case RepairReversal = 'repair_reversal';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case AdjustmentGain = 'adjustment_gain';
    case AdjustmentLoss = 'adjustment_loss';
    case Damaged = 'damaged';
    case ReturnIn = 'return_in';
    case ReturnOut = 'return_out';
    case CountAdjustment = 'count_adjustment';
    case Issue = 'issue';

    /** 1 adds stock, -1 removes stock, 0 may do either (a count variance). */
    public function direction(): int
    {
        return match ($this) {
            self::Opening, self::PurchaseReceipt, self::RepairReversal, self::TransferIn, self::AdjustmentGain, self::ReturnIn => 1,
            self::Sale, self::RepairConsumption, self::TransferOut, self::AdjustmentLoss, self::Damaged, self::ReturnOut, self::Issue => -1,
            self::CountAdjustment => 0,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Opening => 'Opening balance',
            self::PurchaseReceipt => 'Purchase receipt',
            self::Sale => 'Sale',
            self::RepairConsumption => 'Used in repair',
            self::RepairReversal => 'Repair part returned',
            self::TransferOut => 'Transfer out',
            self::TransferIn => 'Transfer in',
            self::AdjustmentGain => 'Adjustment (gain)',
            self::AdjustmentLoss => 'Adjustment (loss)',
            self::Damaged => 'Damaged',
            self::ReturnIn => 'Customer return',
            self::ReturnOut => 'Return to supplier',
            self::CountAdjustment => 'Stock count',
            self::Issue => 'Internal use',
        };
    }
}
