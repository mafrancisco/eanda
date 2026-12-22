<?php

namespace App\Reports\Inventory;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Transfers requested in the range that start or end in one of the chosen branches. */
class TransferReport extends Report
{
    public function key(): string
    {
        return 'transfers';
    }

    public function title(): string
    {
        return 'Transfers';
    }

    public function group(): string
    {
        return self::INVENTORY;
    }

    public function description(): string
    {
        return 'Stock moved between branches: what was asked for, sent and received, and any shortfall.';
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('number', 'Transfer'),
            Column::datetime('requested', 'Requested'),
            Column::text('from', 'From'),
            Column::text('to', 'To'),
            Column::text('status', 'Status'),
            Column::int('requested_units', 'Units asked'),
            Column::int('sent_units', 'Units sent'),
            Column::int('received_units', 'Units received'),
            ...($user->can('products.view-cost') ? [Column::money('value', 'Value sent')] : []),
            Column::text('discrepancy', 'Short'),
        ];
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        $items = DB::table('inventory_transfer_items')->groupBy('transfer_id')
            ->selectRaw('transfer_id, SUM(quantity_requested) AS req, SUM(COALESCE(quantity_released, 0)) AS sent, SUM(COALESCE(quantity_received, 0)) AS got,
                SUM(COALESCE(quantity_released, 0) * COALESCE(unit_cost, 0)) AS val');

        return DB::table('inventory_transfers as tr')->joinSub($items, 'i', 'i.transfer_id', '=', 'tr.id')
            ->join('branches as fb', 'fb.id', '=', 'tr.from_branch_id')->join('branches as tb', 'tb.id', '=', 'tr.to_branch_id')
            ->where('tr.organization_id', $f->organizationId)
            ->where(fn (Builder $q) => $q->whereIn('tr.from_branch_id', $f->branchIds)->orWhereIn('tr.to_branch_id', $f->branchIds))
            ->where('tr.requested_at', '>=', $f->startUtc())->where('tr.requested_at', '<', $f->endUtc())
            ->orderBy('tr.requested_at')
            ->selectRaw("tr.transfer_number AS number, tr.requested_at AS requested, fb.name AS `from`, tb.name AS `to`, tr.status AS status,
                i.req AS requested_units, i.sent AS sent_units, i.got AS received_units, i.val AS value,
                CASE WHEN tr.has_discrepancy = 1 THEN (CASE WHEN tr.discrepancy_resolved_at IS NULL THEN 'Yes, open' ELSE 'Yes, resolved' END) ELSE 'No' END AS discrepancy");
    }

    public function present(array $row): array
    {
        $row['status'] = ucfirst(str_replace('_', ' ', (string) $row['status']));

        return $row;
    }
}
