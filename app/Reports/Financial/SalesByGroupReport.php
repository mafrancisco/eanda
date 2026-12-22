<?php

namespace App\Reports\Financial;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Sales and collections per branch or per cashier. Sales are credited to the cashier who rang them up,
 * payments to the person who took them, and refunds to the person who asked for them.
 */
class SalesByGroupReport extends Report
{
    public const BRANCH = 'branch';

    public const CASHIER = 'cashier';

    public function __construct(private readonly string $by) {}

    public function key(): string
    {
        return $this->by === self::BRANCH ? 'sales-by-branch' : 'sales-by-cashier';
    }

    public function title(): string
    {
        return $this->by === self::BRANCH ? 'Sales per branch' : 'Sales per cashier';
    }

    public function group(): string
    {
        return self::FINANCIAL;
    }

    public function description(): string
    {
        return $this->by === self::BRANCH
            ? 'Each branch side by side: sales, discounts, collections and what is still owed.'
            : 'What each staff member rang up, collected and refunded.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'type', 'method'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('name', $this->by === self::BRANCH ? 'Branch' : 'Staff'),
            Column::int('transactions', 'Sales'),
            Column::money('gross', 'Gross sales'),
            Column::money('discounts', 'Discounts'),
            Column::money('sales', 'Net sales'),
            Column::money('payments', 'Payments received'),
            Column::money('refunds', 'Refunds paid'),
            Column::money('collections', 'Net collections'),
            ...($this->by === self::BRANCH ? [Column::money('outstanding', 'Owed today')] : []),
        ];
    }

    public function source(ReportFilters $f, User $user): array
    {
        [$sale, $pay, $refund] = $this->by === self::BRANCH ? ['t.branch_id', 'p.branch_id', 'r.branch_id'] : ['t.cashier_id', 'p.received_by', 'r.requested_by'];

        $sales = Metrics::salesQuery($f)->selectRaw("{$sale} AS k, COUNT(*) AS c, SUM(t.subtotal) AS g, SUM(t.discount_total) AS d, SUM(t.grand_total) AS s")->groupBy('k')->get()->keyBy('k');
        $payments = Metrics::paymentsQuery($f)->selectRaw("{$pay} AS k, SUM(p.amount) AS a")->groupBy('k')->pluck('a', 'k');
        $refunds = Metrics::refundsQuery($f)->selectRaw("{$refund} AS k, SUM(r.amount) AS a")->groupBy('k')->pluck('a', 'k');

        if ($this->by === self::BRANCH) {
            // Every branch in the filter gets a row, even a quiet one.
            $names = DB::table('branches')->whereIn('id', $f->branchIds)->orderBy('name')->pluck('name', 'id');
        } else {
            $ids = collect($sales->keys())->merge($payments->keys())->merge($refunds->keys())->unique()->filter()->values();
            $names = DB::table('users')->whereIn('id', $ids)->where('organization_id', $f->organizationId)->orderBy('name')->pluck('name', 'id');
        }

        $rows = [];
        foreach ($names as $id => $name) {
            $s = $sales->get($id);
            $paid = Money::of((string) ($payments[$id] ?? '0'));
            $back = Money::of((string) ($refunds[$id] ?? '0'));
            $row = [
                'name' => (string) $name,
                'transactions' => (int) ($s->c ?? 0),
                'gross' => (string) ($s->g ?? '0'),
                'discounts' => (string) ($s->d ?? '0'),
                'sales' => (string) ($s->s ?? '0'),
                'payments' => (string) $paid,
                'refunds' => (string) $back,
                'collections' => (string) $paid->sub($back),
            ];
            if ($this->by === self::BRANCH) {
                $row['outstanding'] = Metrics::outstanding($f->onlyBranch((int) $id));
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
