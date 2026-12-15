<?php

namespace App\Enums;

enum RepairStatus: string
{
    case Received = 'received';
    case ForDiagnosis = 'for_diagnosis';
    case AwaitingApproval = 'awaiting_approval';
    case InProgress = 'in_progress';
    case AwaitingParts = 'awaiting_parts';
    case ForQualityTesting = 'for_quality_testing';
    case ReadyForPickup = 'ready_for_pickup';
    case Released = 'released';
    case Unrepairable = 'unrepairable';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'Received',
            self::ForDiagnosis => 'For Diagnosis',
            self::AwaitingApproval => 'Awaiting Customer Approval',
            self::InProgress => 'In Progress',
            self::AwaitingParts => 'Awaiting Spare Parts',
            self::ForQualityTesting => 'For Quality Testing',
            self::ReadyForPickup => 'Ready for Pickup',
            self::Released => 'Completed / Released',
            self::Unrepairable => 'Unrepairable',
            self::Cancelled => 'Cancelled',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Received => 'slate',
            self::ForDiagnosis => 'blue',
            self::AwaitingApproval => 'amber',
            self::InProgress => 'indigo',
            self::AwaitingParts => 'orange',
            self::ForQualityTesting => 'violet',
            self::ReadyForPickup => 'emerald',
            self::Released => 'green',
            self::Unrepairable, self::Cancelled => 'red',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Released, self::Unrepairable, self::Cancelled], true);
    }

    public function sortOrder(): int
    {
        return array_search($this, self::cases(), true) * 10;
    }
}
