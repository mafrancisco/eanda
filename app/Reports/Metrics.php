<?php

namespace App\Reports;

use App\Enums\RepairStatus;
use App\Models\Transaction;
use App\Services\SettingsService;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every figure the dashboards and reports show, as SQL aggregates. One definition per figure, so a
 * dashboard card and the report behind it can never disagree.
 *
 * Definitions:
 * - Sales: completed transactions by the time they were made (a repair bill counts when the device is
 *   released). Voided and still-open bills are not sales.
 * - Net collections: payments received less refunds paid, each by its own date.
 * - Outstanding balance: what is still owed on every transaction that is not voided, today.
 * - Inventory value: units on hand times their average cost, today. Negative stock is left out.
 */
final class Metrics
{
    /** Index names the queries below rely on (see the migrations for transactions). */
    public const DATE_INDEX = 'transactions_organization_id_branch_id_transacted_at_index';

    public const BALANCE_INDEX = 'transactions_org_branch_balance_index';

    /** Completed sales in the range, with every other filter applied. */
    public static function salesQuery(ReportFilters $f, string $alias = 't'): Builder
    {
        // MySQL prefers the unique (organization_id, transaction_number) index here and reads every transaction the
        // business has. The date index reads only the range: about 4 times faster for a month, far more for a day.
        $q = $f->scope(DB::table("transactions as {$alias}")->forceIndex(self::DATE_INDEX), $alias, 'transacted_at')->where("{$alias}.status", Transaction::COMPLETED);

        return $q
            ->when($f->type, fn (Builder $q, string $type) => $q->where("{$alias}.type", $type))
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where("{$alias}.cashier_id", $id));
    }

    /**
     * @return array{count: int, gross: string, discounts: string, tax: string, sales: string, cost: string}
     */
    public static function sales(ReportFilters $f): array
    {
        $row = self::salesQuery($f)->selectRaw('COUNT(*) AS c, COALESCE(SUM(t.subtotal),0) AS g, COALESCE(SUM(t.discount_total),0) AS d, COALESCE(SUM(t.tax_total),0) AS x, COALESCE(SUM(t.grand_total),0) AS s, COALESCE(SUM(t.total_cost),0) AS k')->first();

        return [
            'count' => (int) $row->c,
            'gross' => (string) Money::of((string) $row->g),
            'discounts' => (string) Money::of((string) $row->d),
            'tax' => (string) Money::of((string) $row->x),
            'sales' => (string) Money::of((string) $row->s),
            'cost' => (string) Money::of((string) $row->k),
        ];
    }

    /** Payments received in the range. */
    public static function paymentsQuery(ReportFilters $f): Builder
    {
        return $f->scope(DB::table('payments as p'), 'p', 'paid_at')
            ->when($f->paymentMethodId, fn (Builder $q, int $id) => $q->where('p.payment_method_id', $id))
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where('p.received_by', $id));
    }

    /** Refunds paid in the range. */
    public static function refundsQuery(ReportFilters $f): Builder
    {
        return $f->scope(DB::table('refunds as r'), 'r', 'refunded_at')
            ->when($f->paymentMethodId, fn (Builder $q, int $id) => $q->where('r.payment_method_id', $id))
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where('r.requested_by', $id));
    }

    /** @return array{payments: string, payment_count: int, refunds: string, refund_count: int, net: string} */
    public static function collections(ReportFilters $f): array
    {
        $paid = self::paymentsQuery($f)->selectRaw('COUNT(*) AS c, COALESCE(SUM(p.amount),0) AS a')->first();
        $back = self::refundsQuery($f)->selectRaw('COUNT(*) AS c, COALESCE(SUM(r.amount),0) AS a')->first();
        $payments = Money::of((string) $paid->a);
        $refunds = Money::of((string) $back->a);

        return [
            'payments' => (string) $payments,
            'payment_count' => (int) $paid->c,
            'refunds' => (string) $refunds,
            'refund_count' => (int) $back->c,
            'net' => (string) $payments->sub($refunds),
        ];
    }

    /**
     * Goods customers gave back in the range, by refund date: their value (tax included), the tax inside
     * that value, and the cost of the units that went back on the shelf.
     *
     * @return array{value: string, tax: string, restocked_cost: string}
     */
    public static function returns(ReportFilters $f): array
    {
        $row = $f->scope(DB::table('refund_items as ri')->join('refunds as r', 'r.id', '=', 'ri.refund_id')->join('transaction_items as ti', 'ti.id', '=', 'ri.transaction_item_id'), 'r', 'refunded_at')
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where('r.requested_by', $id))
            ->selectRaw("COALESCE(SUM(ri.amount),0) AS v,
                COALESCE(SUM(CASE WHEN ti.line_total > 0 THEN ri.amount * ti.tax_amount / ti.line_total ELSE 0 END),0) AS x,
                COALESCE(SUM(CASE WHEN ri.stock_disposition = 'restock' AND ti.unit_cost IS NOT NULL THEN ri.quantity * ti.unit_cost ELSE 0 END),0) AS k")
            ->first();

        return [
            'value' => (string) Money::of((string) $row->v),
            'tax' => (string) Money::of((string) $row->x),
            'restocked_cost' => (string) Money::of((string) $row->k),
        ];
    }

    /** Posted expenses in the range. */
    public static function expensesQuery(ReportFilters $f): Builder
    {
        return DB::table('expenses as e')->where('e.organization_id', $f->organizationId)->whereIn('e.branch_id', $f->branchIds)
            ->where('e.status', 'posted')
            ->whereBetween('e.expense_date', [$f->from->format('Y-m-d'), $f->to->format('Y-m-d')])
            ->when($f->paymentMethodId, fn (Builder $q, int $id) => $q->where('e.payment_method_id', $id))
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where('e.created_by', $id));
    }

    public static function expenses(ReportFilters $f): string
    {
        return (string) Money::of((string) self::expensesQuery($f)->sum('e.amount'));
    }

    /**
     * Revenue, cost and profit for the range, in separate lines. Revenue leaves tax out. Cost comes from
     * the cost recorded on each sold line. Lines with no recorded cost are counted and flagged, never
     * treated as free.
     *
     * @return array<string, string|int>
     */
    public static function profit(ReportFilters $f): array
    {
        $sales = self::sales($f);
        $returns = self::returns($f);
        $expenses = self::expenses($f);

        $revenue = Money::of($sales['sales'])->sub($sales['tax'])->sub(Money::of($returns['value'])->sub($returns['tax']));
        $cost = Money::of($sales['cost'])->sub($returns['restocked_cost']);
        $gross = $revenue->sub($cost);

        $missing = DB::table('transaction_items as ti')->joinSub(self::salesQuery($f)->select('t.id'), 's', 's.id', '=', 'ti.transaction_id')
            ->whereNull('ti.unit_cost')
            ->selectRaw('COUNT(*) AS c, COALESCE(SUM(ti.line_total - ti.tax_amount),0) AS v')->first();

        return [
            'sales' => $sales['sales'],
            'tax' => $sales['tax'],
            'discounts' => $sales['discounts'],
            'returns' => (string) Money::of($returns['value'])->sub($returns['tax']),
            'revenue' => (string) $revenue,
            'cost' => (string) $cost,
            'gross_profit' => (string) $gross,
            'expenses' => $expenses,
            'net_profit' => (string) $gross->sub($expenses),
            'uncosted_lines' => (int) $missing->c,
            'uncosted_revenue' => (string) Money::of((string) $missing->v),
        ];
    }

    /** What is still owed today on transactions that are not voided. */
    public static function outstanding(ReportFilters $f): string
    {
        $sum = DB::table('transactions as t')->forceIndex(self::BALANCE_INDEX)->where('t.organization_id', $f->organizationId)->whereIn('t.branch_id', $f->branchIds)
            ->where('t.status', '!=', Transaction::VOIDED)->where('t.balance', '>', 0)
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where('t.cashier_id', $id))
            ->when($f->type, fn (Builder $q, string $type) => $q->where('t.type', $type))
            ->sum('t.balance');

        return (string) Money::of((string) $sum);
    }

    /** @return list<string> */
    public static function terminalStatuses(): array
    {
        return array_values(array_map(fn (RepairStatus $s) => $s->value, array_filter(RepairStatus::cases(), fn (RepairStatus $s) => $s->isTerminal())));
    }

    /** Repair jobs, with the technician and status filters applied. */
    public static function repairsQuery(ReportFilters $f, string $alias = 'j'): Builder
    {
        return DB::table("repair_jobs as {$alias}")->where("{$alias}.organization_id", $f->organizationId)->whereIn("{$alias}.branch_id", $f->branchIds)
            ->whereNull("{$alias}.deleted_at")
            ->when($f->ownTechnicianId ?? $f->staffId, fn (Builder $q, int $id) => $q->where("{$alias}.technician_id", $id))
            ->when($f->repairStatus, fn (Builder $q, string $s) => $q->where("{$alias}.status_code", $s));
    }

    /** Jobs not yet released, cancelled or written off, today. */
    public static function pendingRepairs(ReportFilters $f): int
    {
        return self::repairsQuery($f)->whereNotIn('j.status_code', self::terminalStatuses())->count();
    }

    /** Jobs released to the customer in the range. */
    public static function completedRepairsQuery(ReportFilters $f): Builder
    {
        return self::repairsQuery($f)->where('j.status_code', RepairStatus::Released->value)
            ->where('j.released_at', '>=', $f->startUtc())->where('j.released_at', '<', $f->endUtc());
    }

    public static function receivedRepairsQuery(ReportFilters $f): Builder
    {
        return self::repairsQuery($f)->where('j.received_at', '>=', $f->startUtc())->where('j.received_at', '<', $f->endUtc());
    }

    /** Units on hand times their average cost, today. */
    public static function inventoryValue(ReportFilters $f): string
    {
        $sum = DB::table('inventory_stocks as s')->where('s.organization_id', $f->organizationId)->whereIn('s.branch_id', $f->branchIds)
            ->where('s.quantity_on_hand', '>', 0)->sum(DB::raw('s.quantity_on_hand * s.average_cost'));

        return (string) Money::of((string) $sum);
    }

    /** Stock rows that have reached their reorder level, the same rule the low-stock alert uses. */
    public static function lowStockQuery(ReportFilters $f): Builder
    {
        return DB::table('inventory_stocks as s')->join('products as p', 'p.id', '=', 's.product_id')
            ->where('s.organization_id', $f->organizationId)->whereIn('s.branch_id', $f->branchIds)
            ->where('p.is_active', true)->whereNull('p.deleted_at')->where('p.reorder_level', '>', 0)
            ->whereColumn('s.quantity_on_hand', '<=', 'p.reorder_level');
    }

    /** Customers with a transaction in the last N days (a setting), counted up to the end of the range. */
    public static function activeCustomers(ReportFilters $f): int
    {
        $days = max(1, (int) app(SettingsService::class)->get($f->organizationId, 'sales.active_customer_days', 90));
        $end = $f->endUtc();
        $start = $f->to->addDay()->startOfDay()->subDays($days)->utc()->format('Y-m-d H:i:s');

        return (int) DB::table('transactions as t')->where('t.organization_id', $f->organizationId)->whereIn('t.branch_id', $f->branchIds)
            ->where('t.status', '!=', Transaction::VOIDED)->whereNotNull('t.customer_id')
            ->where('t.transacted_at', '>=', $start)->where('t.transacted_at', '<', $end)
            ->distinct()->count('t.customer_id');
    }
}
