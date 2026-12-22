<?php

namespace App\Enums;

enum NotificationType: string
{
    case RepairAssigned = 'repair.assigned';
    case RepairStatusChanged = 'repair.status_changed';
    case RepairReady = 'repair.ready';
    case TransferRequested = 'transfer.requested';
    case TransferDecided = 'transfer.decided';
    case TransferShipped = 'transfer.shipped';
    case TransferReceived = 'transfer.received';
    case AdjustmentPending = 'adjustment.pending';
    case CountSubmitted = 'count.submitted';
    case PurchaseOrderPending = 'purchase_order.pending';
    case LowStock = 'stock.low';
    case DrawerUnreconciled = 'cash.unreconciled';
    case WarrantyExpiring = 'warranty.expiring';

    public function label(): string
    {
        return match ($this) {
            self::RepairAssigned => 'A repair is assigned to me',
            self::RepairStatusChanged => 'The status of my repairs changes',
            self::RepairReady => 'A repair is ready for pickup',
            self::TransferRequested => 'A stock transfer needs my approval',
            self::TransferDecided => 'A transfer I requested is approved or rejected',
            self::TransferShipped => 'A transfer is on its way to my branch',
            self::TransferReceived => 'A transfer I requested or sent has been received',
            self::AdjustmentPending => 'A stock adjustment needs my approval',
            self::CountSubmitted => 'A stock count is ready for my review',
            self::PurchaseOrderPending => 'A purchase order needs my approval',
            self::LowStock => 'Products have fallen to their reorder level',
            self::DrawerUnreconciled => 'A closed cash drawer is waiting to be reconciled',
            self::WarrantyExpiring => 'A repair warranty is about to expire',
        };
    }
}
