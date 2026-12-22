<?php

namespace App\Reports\Repairs;

use App\Enums\RepairStatus;
use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;

/** Warranty claims opened in the range, linked to the job they came back from. */
class WarrantyClaimsReport extends Report
{
    public function key(): string
    {
        return 'warranty-claims';
    }

    public function title(): string
    {
        return 'Warranty claims';
    }

    public function group(): string
    {
        return self::REPAIRS;
    }

    public function description(): string
    {
        return 'Devices that came back under warranty, how soon after release, and who did the original repair.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'status'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('claim', 'Claim job'),
            Column::datetime('received', 'Received'),
            Column::text('original', 'Original job'),
            Column::datetime('released', 'Original released'),
            Column::int('days_after', 'Days after release', false),
            Column::text('original_tech', 'Original technician'),
            Column::text('technician', 'Claim technician'),
            Column::text('status', 'Status'),
            Column::text('branch', 'Branch'),
        ];
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        // A technician sees claims on their own original work, not only the claims assigned to them.
        $own = $f->ownTechnicianId;
        $filters = $own === null ? $f : new ReportFilters($f->organizationId, $f->timezone, $f->from, $f->to, $f->branchIds, repairStatus: $f->repairStatus);

        return Metrics::receivedRepairsQuery($filters)->whereNotNull('j.original_repair_job_id')
            ->join('repair_jobs as o', 'o.id', '=', 'j.original_repair_job_id')->join('branches as b', 'b.id', '=', 'j.branch_id')
            ->leftJoin('users as ot', 'ot.id', '=', 'o.technician_id')->leftJoin('users as ct', 'ct.id', '=', 'j.technician_id')
            ->when($own, fn (Builder $q, int $id) => $q->where('o.technician_id', $id))
            ->orderBy('j.received_at')
            ->selectRaw("j.tracking_number AS claim, j.received_at AS received, o.tracking_number AS original, o.released_at AS released,
                DATEDIFF(j.received_at, o.released_at) AS days_after, COALESCE(ot.name, 'Unassigned') AS original_tech,
                COALESCE(ct.name, 'Unassigned') AS technician, j.status_code AS status, b.name AS branch");
    }

    public function present(array $row): array
    {
        $row['status'] = RepairStatus::tryFrom((string) $row['status'])?->label() ?? $row['status'];

        return $row;
    }
}
