<?php

namespace App\Reports\Financial;

use App\Models\Transaction;
use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Everything still owed today, oldest first. Dates do not apply: a balance is owed until it is paid. */
class OutstandingBalancesReport extends Report
{
    public function key(): string
    {
        return 'outstanding-balances';
    }

    public function title(): string
    {
        return 'Outstanding balances';
    }

    public function group(): string
    {
        return self::FINANCIAL;
    }

    public function description(): string
    {
        return 'Every sale and repair bill that is not fully paid, with its age in days.';
    }

    public function filters(): array
    {
        return ['branch', 'type', 'staff'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('number', 'Transaction'),
            Column::datetime('date', 'Date'),
            Column::text('customer', 'Customer'),
            Column::text('phone', 'Phone'),
            Column::text('branch', 'Branch'),
            Column::text('status', 'Status'),
            Column::money('total', 'Total'),
            Column::money('paid', 'Paid'),
            Column::money('balance', 'Owed'),
            Column::int('age', 'Age (days)', false),
        ];
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        return DB::table('transactions as t')->forceIndex(Metrics::BALANCE_INDEX)
            ->leftJoin('customers as c', 'c.id', '=', 't.customer_id')->join('branches as b', 'b.id', '=', 't.branch_id')
            ->where('t.organization_id', $f->organizationId)->whereIn('t.branch_id', $f->branchIds)
            ->where('t.status', '!=', Transaction::VOIDED)->where('t.balance', '>', 0)
            ->when($f->type, fn (Builder $q, string $type) => $q->where('t.type', $type))
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where('t.cashier_id', $id))
            ->orderBy('t.transacted_at')->orderBy('t.id')
            ->selectRaw("t.transaction_number AS number, t.transacted_at AS date, COALESCE(c.full_name, 'Walk-in') AS customer, c.phone AS phone,
                b.name AS branch, CASE t.status WHEN 'open' THEN 'Repair in progress' ELSE 'Completed' END AS status,
                t.grand_total AS total, t.amount_paid AS paid, t.balance AS balance, DATEDIFF(UTC_TIMESTAMP(), t.transacted_at) AS age");
    }
}
