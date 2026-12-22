<?php

namespace App\Reports\Inventory;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Goods received in the range, against a purchase order or directly. */
class PurchaseHistoryReport extends Report
{
    public function key(): string
    {
        return 'purchase-history';
    }

    public function title(): string
    {
        return 'Purchase history';
    }

    public function group(): string
    {
        return self::INVENTORY;
    }

    public function description(): string
    {
        return 'Every delivery received: supplier, purchase order, units and value.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'staff'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::datetime('date', 'Received'),
            Column::text('receipt', 'Receipt'),
            Column::text('branch', 'Branch'),
            Column::text('supplier', 'Supplier'),
            Column::text('po', 'Purchase order'),
            Column::text('invoice', 'Supplier invoice'),
            Column::int('lines', 'Lines'),
            Column::int('units', 'Units'),
            ...($user->can('products.view-cost') ? [Column::money('value', 'Value')] : []),
            Column::text('by', 'Received by'),
        ];
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        $items = DB::table('purchase_receipt_items')->groupBy('purchase_receipt_id')
            ->selectRaw('purchase_receipt_id, COUNT(*) AS line_count, SUM(quantity) AS units, SUM(quantity * unit_cost) AS val');

        return $f->scope(DB::table('purchase_receipts as pr'), 'pr', 'received_at')
            ->joinSub($items, 'i', 'i.purchase_receipt_id', '=', 'pr.id')
            ->join('branches as b', 'b.id', '=', 'pr.branch_id')->join('users as u', 'u.id', '=', 'pr.received_by')
            ->leftJoin('suppliers as s', 's.id', '=', 'pr.supplier_id')->leftJoin('purchase_orders as po', 'po.id', '=', 'pr.purchase_order_id')
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where('pr.received_by', $id))
            ->orderBy('pr.received_at')
            ->selectRaw("pr.received_at AS date, pr.receipt_number AS receipt, b.name AS branch, COALESCE(s.name, 'No supplier') AS supplier,
                COALESCE(po.po_number, 'Direct') AS po, pr.supplier_invoice_no AS invoice, i.line_count AS `lines`, i.units AS units, i.val AS value, u.name AS `by`");
    }
}
