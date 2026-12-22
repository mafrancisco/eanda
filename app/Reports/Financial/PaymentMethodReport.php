<?php

namespace App\Reports\Financial;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Money in and out per payment method, by the day it happened. */
class PaymentMethodReport extends Report
{
    public function key(): string
    {
        return 'payment-methods';
    }

    public function title(): string
    {
        return 'Payment method summary';
    }

    public function group(): string
    {
        return self::FINANCIAL;
    }

    public function description(): string
    {
        return 'Payments received and refunds paid per method. Use it to match the drawer, the e-wallet and the bank statement.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'method', 'staff'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('method', 'Method'),
            Column::int('payment_count', 'Payments'),
            Column::money('payments', 'Received'),
            Column::int('refund_count', 'Refunds'),
            Column::money('refunds', 'Refunded'),
            Column::money('net', 'Net'),
        ];
    }

    public function source(ReportFilters $f, User $user): array
    {
        $paid = Metrics::paymentsQuery($f)->selectRaw('p.payment_method_id AS k, COUNT(*) AS c, SUM(p.amount) AS a')->groupBy('k')->get()->keyBy('k');
        $back = Metrics::refundsQuery($f)->selectRaw('r.payment_method_id AS k, COUNT(*) AS c, SUM(r.amount) AS a')->groupBy('k')->get()->keyBy('k');

        $methods = DB::table('payment_methods')->where('organization_id', $f->organizationId)
            ->when($f->paymentMethodId, fn ($q, int $id) => $q->where('id', $id))->orderBy('sort_order')->get(['id', 'name']);

        /** @var list<array<string, mixed>> $rows */
        $rows = $methods->map(function ($m) use ($paid, $back) {
            $in = Money::of((string) ($paid->get($m->id)->a ?? '0'));
            $out = Money::of((string) ($back->get($m->id)->a ?? '0'));

            return [
                'method' => $m->name,
                'payment_count' => (int) ($paid->get($m->id)->c ?? 0),
                'payments' => (string) $in,
                'refund_count' => (int) ($back->get($m->id)->c ?? 0),
                'refunds' => (string) $out,
                'net' => (string) $in->sub($out),
            ];
        })->values()->all();

        return $rows;
    }
}
