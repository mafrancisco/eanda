<?php

namespace App\Reports\Repairs;

use App\Enums\RepairStatus;
use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;

/**
 * Lists of repair jobs: received in the range, released in the range, still pending today, or
 * cancelled in the range. A technician without repairs.view-all sees only their own jobs.
 */
class RepairListReport extends Report
{
    public const RECEIVED = 'received';

    public const COMPLETED = 'completed';

    public const PENDING = 'pending';

    public const CANCELLED = 'cancelled';

    public function __construct(private readonly string $kind) {}

    public function key(): string
    {
        return 'repairs-'.$this->kind;
    }

    public function title(): string
    {
        return match ($this->kind) {
            self::RECEIVED => 'Jobs received',
            self::COMPLETED => 'Jobs completed',
            self::PENDING => 'Pending jobs',
            default => 'Cancelled jobs',
        };
    }

    public function group(): string
    {
        return self::REPAIRS;
    }

    public function description(): string
    {
        return match ($this->kind) {
            self::RECEIVED => 'Devices received in the range, with their current status.',
            self::COMPLETED => 'Devices released to the customer in the range, with turnaround and the final bill.',
            self::PENDING => 'Every job not yet released, cancelled or written off, oldest first.',
            default => 'Jobs cancelled in the range, with the reason given.',
        };
    }

    public function filters(): array
    {
        return match ($this->kind) {
            self::PENDING => ['branch', 'staff', 'status'],
            self::RECEIVED => ['dates', 'branch', 'staff', 'status'],
            default => ['dates', 'branch', 'staff'],
        };
    }

    public function columns(ReportFilters $f, User $user): array
    {
        $base = [Column::text('tracking', 'Job'), Column::datetime('received', 'Received'), Column::text('branch', 'Branch'), Column::text('customer', 'Customer'), Column::text('device', 'Device'), Column::text('technician', 'Technician')];

        return match ($this->kind) {
            self::RECEIVED => [...$base, Column::text('status', 'Status now'), Column::money('estimate', 'Estimate')],
            self::COMPLETED => [...$base, Column::datetime('released', 'Released'), Column::decimal('days', 'Days in shop'), Column::money('billed', 'Billed'), Column::money('owed', 'Still owed')],
            self::PENDING => [...$base, Column::text('status', 'Status'), Column::int('age', 'Age (days)', false), Column::datetime('due', 'Due'), Column::text('overdue', 'Overdue'), Column::money('owed', 'Owed')],
            default => [...$base, Column::datetime('cancelled', 'Cancelled'), Column::text('reason', 'Reason'), Column::text('by', 'Cancelled by')],
        };
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        $q = match ($this->kind) {
            self::RECEIVED => Metrics::receivedRepairsQuery($f)->orderBy('j.received_at'),
            self::COMPLETED => Metrics::completedRepairsQuery($f)->orderBy('j.released_at'),
            self::PENDING => Metrics::repairsQuery($f)->whereNotIn('j.status_code', Metrics::terminalStatuses())->orderBy('j.received_at'),
            default => Metrics::repairsQuery($f)->where('j.status_code', RepairStatus::Cancelled->value),
        };

        $q->join('branches as b', 'b.id', '=', 'j.branch_id')->join('customers as c', 'c.id', '=', 'j.customer_id')
            ->join('devices as d', 'd.id', '=', 'j.device_id')->leftJoin('users as tech', 'tech.id', '=', 'j.technician_id')
            ->leftJoin('transactions as t', 't.id', '=', 'j.transaction_id');

        $select = "j.tracking_number AS tracking, j.received_at AS received, b.name AS branch, c.full_name AS customer,
            TRIM(CONCAT(COALESCE(d.brand_text, ''), ' ', COALESCE(d.model_text, ''))) AS device, COALESCE(tech.name, 'Unassigned') AS technician";

        return match ($this->kind) {
            self::RECEIVED => $q->selectRaw("{$select}, j.status_code AS status, j.estimated_cost AS estimate"),
            self::COMPLETED => $q->selectRaw("{$select}, j.released_at AS released, TIMESTAMPDIFF(MINUTE, j.received_at, j.released_at) / 1440 AS days,
                COALESCE(t.grand_total, 0) AS billed, COALESCE(t.balance, 0) AS owed"),
            self::PENDING => $q->selectRaw("{$select}, j.status_code AS status, DATEDIFF(UTC_TIMESTAMP(), j.received_at) AS age, j.estimated_completion_at AS due,
                CASE WHEN j.estimated_completion_at IS NOT NULL AND j.estimated_completion_at < UTC_TIMESTAMP() THEN 'Yes' ELSE 'No' END AS overdue, j.balance AS owed"),
            default => $q->join('repair_status_histories as h', function ($join) {
                $join->on('h.repair_job_id', '=', 'j.id')->where('h.new_status', RepairStatus::Cancelled->value);
            })->leftJoin('users as hu', 'hu.id', '=', 'h.changed_by')
                ->where('h.created_at', '>=', $f->startUtc())->where('h.created_at', '<', $f->endUtc())
                ->orderBy('h.created_at')
                ->selectRaw("{$select}, h.created_at AS cancelled, h.remarks AS reason, hu.name AS `by`"),
        };
    }

    public function present(array $row): array
    {
        if (isset($row['status'])) {
            $row['status'] = RepairStatus::tryFrom((string) $row['status'])?->label() ?? $row['status'];
        }

        return $row;
    }
}
