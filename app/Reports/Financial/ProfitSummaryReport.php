<?php

namespace App\Reports\Financial;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * Revenue, cost and profit as separate lines, never one blended number. Revenue leaves tax out and
 * takes returned goods off. Cost is what was recorded on each line sold. Lines sold without a cost
 * are counted in a warning instead of being treated as free.
 */
class ProfitSummaryReport extends Report
{
    public function key(): string
    {
        return 'profit-summary';
    }

    public function title(): string
    {
        return 'Profit and revenue summary';
    }

    public function group(): string
    {
        return self::FINANCIAL;
    }

    public function description(): string
    {
        return 'Sales, tax, returns, revenue, cost of goods, gross profit, expenses and net profit, then the money actually collected.';
    }

    public function extraPermission(): ?string
    {
        return 'reports.profit';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'type'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [Column::text('line', 'Line'), Column::money('amount', 'Amount', false), Column::text('note', 'How it is worked out')];
    }

    public function source(ReportFilters $f, User $user): array
    {
        $p = Metrics::profit($f);
        $c = Metrics::collections($f);

        return [
            ['line' => 'Net sales (tax included)', 'amount' => $p['sales'], 'note' => 'Completed sales after discounts'],
            ['line' => 'Discounts given', 'amount' => $p['discounts'], 'note' => 'Already taken off net sales'],
            ['line' => 'Tax in sales', 'amount' => $p['tax'], 'note' => 'Collected for the government, not revenue'],
            ['line' => 'Returns (tax excluded)', 'amount' => $p['returns'], 'note' => 'Goods customers gave back in the range'],
            ['line' => 'Revenue', 'amount' => $p['revenue'], 'note' => 'Net sales less tax and returns'],
            ['line' => 'Cost of goods sold', 'amount' => $p['cost'], 'note' => 'Recorded cost of what was sold, less what went back on the shelf'],
            ['line' => 'Gross profit', 'amount' => $p['gross_profit'], 'note' => 'Revenue less cost of goods'],
            ['line' => 'Expenses', 'amount' => $p['expenses'], 'note' => 'Posted expenses dated in the range'],
            ['line' => 'Net profit', 'amount' => $p['net_profit'], 'note' => 'Gross profit less expenses'],
            ['line' => 'Payments received', 'amount' => $c['payments'], 'note' => 'Money in, by payment date'],
            ['line' => 'Refunds paid', 'amount' => $c['refunds'], 'note' => 'Money out, by refund date'],
            ['line' => 'Net collections', 'amount' => $c['net'], 'note' => 'Payments less refunds. Revenue is not cash.'],
        ];
    }

    public function notes(ReportFilters $f, User $user): array
    {
        $p = Metrics::profit($f);

        if ($p['uncosted_lines'] === 0) {
            return [];
        }

        return [__(':n line(s) sold for :value (tax excluded) have no recorded cost, so profit for them is not known. These are mostly services and custom charges. They are counted in revenue but not given a cost of zero.', [
            'n' => $p['uncosted_lines'], 'value' => $p['uncosted_revenue'],
        ])];
    }
}
