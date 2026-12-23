<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Proves the money records still agree with each other: every transaction with its payments, refunds,
 * returns and lines; every drawer with its cash ledger; every repair job with its bill; every purchase
 * order with its supplier payments and receipts. It only reads. Each check is one SQL query, so it is
 * safe to run on production.
 */
class ReconcileCash extends Command
{
    protected $signature = 'cash:reconcile-check {--organization= : Check one organization id only}';

    protected $description = 'Compare transactions, drawers, repair bills and purchase orders with the rows behind them';

    /** @var list<string> */
    private array $problems = [];

    public function handle(): int
    {
        $org = $this->option('organization');
        $scope = fn (Builder $q, string $alias) => $org === null ? $q : $q->where("{$alias}.organization_id", (int) $org);

        $payments = DB::table('payments')->groupBy('transaction_id')->selectRaw('transaction_id, SUM(amount) AS s');
        $refunds = DB::table('refunds')->groupBy('transaction_id')->selectRaw('transaction_id, SUM(amount) AS s');
        $returns = DB::table('refund_items as ri')->join('refunds as r', 'r.id', '=', 'ri.refund_id')->groupBy('r.transaction_id')->selectRaw('r.transaction_id, SUM(ri.amount) AS s');
        $lines = DB::table('transaction_items')->groupBy('transaction_id')->selectRaw('transaction_id, SUM(line_total) AS s');

        $transactions = $scope(DB::table('transactions as t'), 't')
            ->leftJoinSub($payments, 'p', 'p.transaction_id', '=', 't.id')
            ->leftJoinSub($refunds, 'r', 'r.transaction_id', '=', 't.id')
            ->leftJoinSub($returns, 'x', 'x.transaction_id', '=', 't.id')
            ->leftJoinSub($lines, 'l', 'l.transaction_id', '=', 't.id');

        $this->report((clone $transactions)->whereRaw('t.amount_paid <> COALESCE(p.s, 0)')
            ->get(['t.transaction_number AS n', 't.amount_paid AS a', DB::raw('COALESCE(p.s, 0) AS b')]), '{n}: amount paid is {a}, its payments add up to {b}.');
        $this->report((clone $transactions)->whereRaw('t.refunded_total <> COALESCE(r.s, 0)')
            ->get(['t.transaction_number AS n', 't.refunded_total AS a', DB::raw('COALESCE(r.s, 0) AS b')]), '{n}: refunded total is {a}, its refunds add up to {b}.');
        $this->report((clone $transactions)->whereRaw('t.returned_total <> COALESCE(x.s, 0)')
            ->get(['t.transaction_number AS n', 't.returned_total AS a', DB::raw('COALESCE(x.s, 0) AS b')]), '{n}: returned total is {a}, its returned lines add up to {b}.');
        $this->report((clone $transactions)->where('t.status', '!=', 'open')->whereRaw('t.grand_total <> COALESCE(l.s, 0)')
            ->get(['t.transaction_number AS n', 't.grand_total AS a', DB::raw('COALESCE(l.s, 0) AS b')]), '{n}: total is {a}, its lines add up to {b}.');
        $this->report((clone $transactions)->whereRaw("t.balance <> CASE WHEN t.status = 'voided' THEN 0 ELSE GREATEST(t.grand_total - t.returned_total - (t.amount_paid - t.refunded_total), 0) END")
            ->get(['t.transaction_number AS n', 't.balance AS a']), '{n}: balance {a} does not follow from its total, returns, payments and refunds.');
        $this->report((clone $transactions)->whereRaw('t.refunded_total > t.amount_paid')
            ->get(['t.transaction_number AS n', 't.refunded_total AS a', 't.amount_paid AS b']), '{n}: refunded {a}, more than the {b} paid.');

        // Cash. Every cash payment, refund and expense has its line in the drawer ledger, for the same amount and direction.
        foreach ([['payments', 'payment_id', 'in', 'payment_number'], ['refunds', 'refund_id', 'out', 'refund_number'], ['expenses', 'expense_id', 'out', 'expense_number']] as [$table, $key, $direction, $number]) {
            $this->report($scope(DB::table("{$table} as d"), 'd')->whereNotNull('d.cash_drawer_id')
                ->leftJoin('cash_movements as m', "m.{$key}", '=', 'd.id')
                ->where(fn (Builder $q) => $q->whereNull('m.id')->orWhereColumn('m.amount', '!=', 'd.amount')->orWhere('m.direction', '!=', $direction)->orWhereColumn('m.cash_drawer_id', '!=', 'd.cash_drawer_id'))
                ->get(["d.{$number} AS n"]), "{n}: paid in cash but the drawer ledger has no matching {$direction} line.");
        }

        // A counted drawer's expected cash is its ledger, and the variance is the count less that.
        $net = DB::table('cash_movements')->groupBy('cash_drawer_id')->selectRaw("cash_drawer_id, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) AS s");
        $drawers = $scope(DB::table('cash_drawers as c'), 'c')->where('c.status', '!=', 'open')->leftJoinSub($net, 'n', 'n.cash_drawer_id', '=', 'c.id');
        $this->report((clone $drawers)->whereRaw('c.expected_cash <> COALESCE(n.s, 0)')
            ->get(['c.id AS n', 'c.expected_cash AS a', DB::raw('COALESCE(n.s, 0) AS b')]), 'drawer {n}: expected cash is {a}, its ledger adds up to {b}.');
        $this->report((clone $drawers)->whereRaw('c.variance <> c.counted_cash - c.expected_cash')
            ->get(['c.id AS n', 'c.variance AS a']), 'drawer {n}: variance {a} is not the count less the expected cash.');
        $this->report($scope(DB::table('cash_movements as m'), 'm')->join('cash_drawers as c', 'c.id', '=', 'm.cash_drawer_id')->whereColumn('m.branch_id', '!=', 'c.branch_id')
            ->get(['m.id AS n']), 'cash movement {n}: recorded in a different branch from its drawer.');
        $this->report($scope(DB::table('payments as p'), 'p')->join('transactions as t', 't.id', '=', 'p.transaction_id')->whereColumn('p.branch_id', '!=', 't.branch_id')
            ->get(['p.payment_number AS n']), '{n}: recorded in a different branch from its transaction.');

        // Repair jobs show what their bill says.
        $this->report($scope(DB::table('repair_jobs as j'), 'j')->join('transactions as t', 't.id', '=', 'j.transaction_id')
            ->where(fn (Builder $q) => $q->whereRaw("j.balance <> CASE WHEN t.status = 'voided' THEN 0 ELSE t.balance END")
                ->orWhereRaw('j.down_payment <> GREATEST(t.amount_paid - t.refunded_total, 0)'))
            ->get(['j.tracking_number AS n']), '{n}: the paid and owed amounts on the job differ from its bill.');

        // Purchase orders: supplier payments and goods received.
        $paid = DB::table('supplier_payments')->groupBy('purchase_order_id')->selectRaw('purchase_order_id, SUM(amount) AS s');
        $this->report($scope(DB::table('purchase_orders as o'), 'o')->leftJoinSub($paid, 'p', 'p.purchase_order_id', '=', 'o.id')->whereRaw('o.amount_paid <> COALESCE(p.s, 0)')
            ->get(['o.po_number AS n', 'o.amount_paid AS a', DB::raw('COALESCE(p.s, 0) AS b')]), '{n}: amount paid is {a}, its supplier payments add up to {b}.');
        $received = DB::table('purchase_receipt_items')->whereNotNull('purchase_order_item_id')->groupBy('purchase_order_item_id')->selectRaw('purchase_order_item_id, SUM(quantity) AS s');
        $this->report($scope(DB::table('purchase_order_items as i'), 'o')->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->leftJoinSub($received, 'r', 'r.purchase_order_item_id', '=', 'i.id')->whereRaw('i.quantity_received <> COALESCE(r.s, 0)')
            ->get(['o.po_number AS n', 'i.id AS a']), '{n}: line {a} shows a received quantity its receipts do not add up to.');

        if ($this->problems === []) {
            $this->info('Money records agree: transactions, drawers, repair bills and purchase orders checked.');

            return self::SUCCESS;
        }

        foreach ($this->problems as $problem) {
            $this->error($problem);
        }
        $this->error(count($this->problems).' problem(s) found.');

        return self::FAILURE;
    }

    /** @param  iterable<object>  $rows */
    private function report(iterable $rows, string $message): void
    {
        foreach ($rows as $row) {
            $r = (array) $row;
            $this->problems[] = strtr($message, ['{n}' => (string) $r['n'], '{a}' => (string) ($r['a'] ?? ''), '{b}' => (string) ($r['b'] ?? '')]);
        }
    }
}
