<?php

namespace App\Reports\Repairs;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/**
 * How long jobs released in the range took, per branch and overall: from received to ready for
 * pickup, and from received to released. Ready is the moment the work was done. Released adds the
 * time the device waited for the customer.
 */
class CompletionTimeReport extends Report
{
    public function key(): string
    {
        return 'completion-time';
    }

    public function title(): string
    {
        return 'Average completion time';
    }

    public function group(): string
    {
        return self::REPAIRS;
    }

    public function description(): string
    {
        return 'Average and longest days from received to ready, and from received to released, for jobs released in the range.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'staff'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('branch', 'Branch'),
            // The "All branches" row is already the total, so the column is not added up.
            Column::int('jobs', 'Jobs released', false),
            Column::decimal('to_ready', 'Average days to ready'),
            Column::decimal('to_ready_max', 'Longest days to ready'),
            Column::decimal('to_release', 'Average days to release'),
            Column::decimal('to_release_max', 'Longest days to release'),
        ];
    }

    public function source(ReportFilters $f, User $user): array
    {
        $ready = 'TIMESTAMPDIFF(MINUTE, j.received_at, COALESCE(j.completed_at, j.released_at)) / 1440';
        $release = 'TIMESTAMPDIFF(MINUTE, j.received_at, j.released_at) / 1440';
        $agg = "COUNT(*) AS jobs, AVG({$ready}) AS to_ready, MAX({$ready}) AS to_ready_max, AVG({$release}) AS to_release, MAX({$release}) AS to_release_max";

        $byBranch = Metrics::completedRepairsQuery($f)->selectRaw("j.branch_id AS k, {$agg}")->groupBy('k')->get()->keyBy('k');
        $all = Metrics::completedRepairsQuery($f)->selectRaw($agg)->first();
        $names = DB::table('branches')->whereIn('id', $f->branchIds)->orderBy('name')->pluck('name', 'id');

        $row = fn (string $label, ?\stdClass $r) => [
            'branch' => $label,
            'jobs' => (int) ($r->jobs ?? 0),
            'to_ready' => $r?->to_ready !== null ? (string) $r->to_ready : null,
            'to_ready_max' => $r?->to_ready_max !== null ? (string) $r->to_ready_max : null,
            'to_release' => $r?->to_release !== null ? (string) $r->to_release : null,
            'to_release_max' => $r?->to_release_max !== null ? (string) $r->to_release_max : null,
        ];

        $rows = [];
        foreach ($names as $id => $name) {
            $rows[] = $row((string) $name, $byBranch->get($id));
        }
        if (count($names) > 1) {
            $rows[] = $row(__('All branches'), $all);
        }

        return $rows;
    }
}
