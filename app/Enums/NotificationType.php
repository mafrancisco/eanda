<?php

namespace App\Enums;

enum NotificationType: string
{
    case RepairAssigned = 'repair.assigned';
    case RepairStatusChanged = 'repair.status_changed';
    case RepairReady = 'repair.ready';

    public function label(): string
    {
        return match ($this) {
            self::RepairAssigned => 'A repair is assigned to me',
            self::RepairStatusChanged => 'The status of my repairs changes',
            self::RepairReady => 'A repair is ready for pickup',
        };
    }
}
