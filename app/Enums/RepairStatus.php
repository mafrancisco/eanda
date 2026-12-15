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

    /**
     * Statuses a job may move to from this one. Code-defined so reports stay reliable.
     * Any non-terminal status may also move to Cancelled.
     *
     * @return list<self>
     */
    public function next(): array
    {
        $next = match ($this) {
            self::Received => [self::ForDiagnosis],
            self::ForDiagnosis => [self::AwaitingApproval, self::Unrepairable],
            self::AwaitingApproval => [self::InProgress],
            self::InProgress => [self::AwaitingParts, self::ForQualityTesting],
            self::AwaitingParts => [self::InProgress],
            self::ForQualityTesting => [self::ReadyForPickup, self::InProgress],
            self::ReadyForPickup => [self::Released],
            self::Released, self::Unrepairable, self::Cancelled => [],
        };

        return $this->isTerminal() ? [] : [...$next, self::Cancelled];
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    /** Work has started once the job reaches In Progress. */
    public function isWorkStarted(): bool
    {
        return in_array($this, [self::InProgress, self::AwaitingParts, self::ForQualityTesting, self::ReadyForPickup], true);
    }

    /** Whether moving from this status to $to needs a remark (stored in the history and audit trail). */
    public function requiresRemarks(self $to): bool
    {
        return in_array($to, [self::Cancelled, self::Unrepairable], true)
            || ($this === self::ForQualityTesting && $to === self::InProgress)
            // The note records how the customer approved the estimate.
            || ($this === self::AwaitingApproval && $to === self::InProgress);
    }

    /** Targets a technician may set on a job assigned to them. */
    public function isTechnicianTarget(): bool
    {
        return in_array($this, [
            self::AwaitingApproval, self::InProgress, self::AwaitingParts,
            self::ForQualityTesting, self::ReadyForPickup, self::Unrepairable,
        ], true);
    }

    public function sortOrder(): int
    {
        return array_search($this, self::cases(), true) * 10;
    }
}
