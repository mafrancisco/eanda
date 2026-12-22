<?php

namespace App\Reports\Repairs;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Each technician's work in the range: jobs received for them, jobs released, jobs still open,
 * average days to ready, labor billed, and warranty claims that came back on their jobs.
 */
class TechnicianPerformanceReport extends Report
{
    public function key(): string
    {
        return 'technician-performance';
    }

    public function title(): string
    {
        return 'Technician performance';
    }

    public function group(): string
    {
        return self::REPAIRS;
    }

    public function description(): string
    {
        return 'Jobs, turnaround, labor billed and warranty claims per technician. A technician sees only their own line.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'staff'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('name', 'Technician'),
            Column::int('received', 'Jobs received'),
            Column::int('completed', 'Jobs released'),
            Column::int('pending', 'Open now'),
            Column::decimal('avg_days', 'Average days to ready'),
            Column::money('labor', 'Labor billed'),
            Column::int('claims', 'Warranty claims'),
        ];
    }

    public function source(ReportFilters $f, User $user): array
    {
        $received = Metrics::receivedRepairsQuery($f)->whereNotNull('j.technician_id')->selectRaw('j.technician_id AS k, COUNT(*) AS c')->groupBy('k')->pluck('c', 'k');
        $completed = Metrics::completedRepairsQuery($f)->whereNotNull('j.technician_id')
            ->selectRaw('j.technician_id AS k, COUNT(*) AS c, AVG(TIMESTAMPDIFF(MINUTE, j.received_at, COALESCE(j.completed_at, j.released_at))) / 1440 AS d')->groupBy('k')->get()->keyBy('k');
        $pending = Metrics::repairsQuery($f)->whereNotIn('j.status_code', Metrics::terminalStatuses())->whereNotNull('j.technician_id')
            ->selectRaw('j.technician_id AS k, COUNT(*) AS c')->groupBy('k')->pluck('c', 'k');
        $labor = DB::table('repair_labor as l')->join('repair_jobs as j', 'j.id', '=', 'l.repair_job_id')
            ->where('l.organization_id', $f->organizationId)->whereIn('l.branch_id', $f->branchIds)->whereNotNull('l.technician_id')
            ->when($f->ownTechnicianId ?? $f->staffId, fn ($q, int $id) => $q->where('l.technician_id', $id))
            ->where('l.created_at', '>=', $f->startUtc())->where('l.created_at', '<', $f->endUtc())
            ->selectRaw('l.technician_id AS k, SUM(l.amount) AS a')->groupBy('k')->pluck('a', 'k');
        // A claim counts against the technician of the original job.
        $claims = Metrics::receivedRepairsQuery($f->between($f->from, $f->to))->whereNotNull('j.original_repair_job_id')
            ->join('repair_jobs as o', 'o.id', '=', 'j.original_repair_job_id')->whereNotNull('o.technician_id')
            ->selectRaw('o.technician_id AS k, COUNT(*) AS c')->groupBy('k')->pluck('c', 'k');

        $ids = collect($received->keys())->merge($completed->keys())->merge($pending->keys())->merge($labor->keys())->merge($claims->keys())->unique()->values();
        if ($f->ownTechnicianId !== null) {
            $ids = collect([$f->ownTechnicianId]);
        }
        $names = DB::table('users')->where('organization_id', $f->organizationId)->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id');

        $rows = [];
        foreach ($names as $id => $name) {
            $c = $completed->get($id);
            $rows[] = [
                'name' => (string) $name,
                'received' => (int) ($received[$id] ?? 0),
                'completed' => (int) ($c->c ?? 0),
                'pending' => (int) ($pending[$id] ?? 0),
                'avg_days' => $c !== null ? (string) $c->d : null,
                'labor' => (string) Money::of((string) ($labor[$id] ?? '0')),
                'claims' => (int) ($claims[$id] ?? 0),
            ];
        }

        return $rows;
    }
}
