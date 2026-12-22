<?php

namespace App\Reports\Financial;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Sales and collections per day, week, month or year. Every period in the range gets a row, so a
 * quiet day shows as zero instead of disappearing. Sales come from completed transactions by the
 * time they were made. Collections come from payments and refunds by the day they happened.
 */
class PeriodSalesReport extends Report
{
    public const DAY = 'day';

    public const WEEK = 'week';

    public const MONTH = 'month';

    public const YEAR = 'year';

    public function __construct(private readonly string $period) {}

    public function key(): string
    {
        return match ($this->period) {
            self::DAY => 'daily-sales',
            self::WEEK => 'weekly-sales',
            self::MONTH => 'monthly-sales',
            default => 'annual-sales',
        };
    }

    public function title(): string
    {
        return match ($this->period) {
            self::DAY => 'Daily sales',
            self::WEEK => 'Weekly sales',
            self::MONTH => 'Monthly sales',
            default => 'Annual sales',
        };
    }

    public function group(): string
    {
        return self::FINANCIAL;
    }

    public function description(): string
    {
        return 'Gross sales, discounts, tax and net sales per '.$this->period.', with the payments received and refunds paid in the same '.$this->period.'.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'type', 'method', 'staff'];
    }

    public function defaultFrom(CarbonImmutable $today): CarbonImmutable
    {
        return match ($this->period) {
            self::DAY => $today->startOfMonth(),
            self::WEEK => $today->subWeeks(11)->startOfWeek(),
            self::MONTH => $today->startOfYear(),
            default => $today->subYears(2)->startOfYear(),
        };
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('period', match ($this->period) {
                self::DAY => 'Day', self::WEEK => 'Week starting', self::MONTH => 'Month', default => 'Year',
            }),
            Column::int('transactions', 'Sales'),
            Column::money('gross', 'Gross sales'),
            Column::money('discounts', 'Discounts'),
            Column::money('tax', 'Tax'),
            Column::money('sales', 'Net sales'),
            Column::money('payments', 'Payments received'),
            Column::money('refunds', 'Refunds paid'),
            Column::money('collections', 'Net collections'),
        ];
    }

    public function source(ReportFilters $f, User $user): array
    {
        [$bucket, $bindings] = $this->bucket('t.transacted_at');
        $sales = Metrics::salesQuery($f)
            ->selectRaw($bucket.' AS k, COUNT(*) AS c, SUM(t.subtotal) AS g, SUM(t.discount_total) AS d, SUM(t.tax_total) AS x, SUM(t.grand_total) AS s', array_fill(0, $bindings, $f->offsetMinutes()))
            ->groupBy('k')->get()->keyBy('k');
        $payments = $this->sumBy(Metrics::paymentsQuery($f), $f, 'p.paid_at', 'p.amount');
        $refunds = $this->sumBy(Metrics::refundsQuery($f), $f, 'r.refunded_at', 'r.amount');

        $rows = [];
        foreach ($this->periods($f) as $key => $label) {
            $s = $sales->get($key);
            $paid = Money::of((string) ($payments[$key] ?? '0'));
            $back = Money::of((string) ($refunds[$key] ?? '0'));
            $rows[] = [
                'period' => $label,
                'transactions' => (int) ($s->c ?? 0),
                'gross' => (string) ($s->g ?? '0'),
                'discounts' => (string) ($s->d ?? '0'),
                'tax' => (string) ($s->x ?? '0'),
                'sales' => (string) ($s->s ?? '0'),
                'payments' => (string) $paid,
                'refunds' => (string) $back,
                'collections' => (string) $paid->sub($back),
            ];
        }

        return $rows;
    }

    /**
     * @param  literal-string  $column
     * @param  literal-string  $amount
     * @return array<string, string>
     */
    private function sumBy(Builder $query, ReportFilters $f, string $column, string $amount): array
    {
        [$bucket, $bindings] = $this->bucket($column);

        return $query->selectRaw($bucket.' AS k, SUM('.$amount.') AS a', array_fill(0, $bindings, $f->offsetMinutes()))
            ->groupBy('k')->pluck('a', 'k')->map(fn ($v) => (string) $v)->all();
    }

    /**
     * SQL that turns a UTC timestamp into this report's period key, in local time, and how many times
     * the UTC offset must be bound into it.
     *
     * @param  literal-string  $column
     * @return array{0: literal-string, 1: int}
     */
    private function bucket(string $column): array
    {
        $day = 'DATE(DATE_ADD('.$column.', INTERVAL ? MINUTE))';

        return match ($this->period) {
            self::DAY => ["DATE_FORMAT({$day}, '%Y-%m-%d')", 1],
            self::WEEK => ["DATE_FORMAT(DATE_SUB({$day}, INTERVAL WEEKDAY({$day}) DAY), '%Y-%m-%d')", 2],
            self::MONTH => ["DATE_FORMAT({$day}, '%Y-%m')", 1],
            default => ["CAST(YEAR({$day}) AS CHAR)", 1],
        };
    }

    /**
     * Every period the range touches, key => label, in order.
     *
     * @return array<string, string>
     */
    private function periods(ReportFilters $f): array
    {
        $out = [];
        $cursor = match ($this->period) {
            self::WEEK => $f->from->startOfWeek(),
            self::MONTH => $f->from->startOfMonth(),
            self::YEAR => $f->from->startOfYear(),
            default => $f->from,
        };

        while ($cursor->lessThanOrEqualTo($f->to)) {
            [$key, $label, $next] = match ($this->period) {
                self::DAY => [$cursor->format('Y-m-d'), $cursor->format('Y-m-d'), $cursor->addDay()],
                self::WEEK => [$cursor->format('Y-m-d'), $cursor->format('Y-m-d'), $cursor->addWeek()],
                self::MONTH => [$cursor->format('Y-m'), $cursor->format('F Y'), $cursor->addMonth()],
                default => [$cursor->format('Y'), $cursor->format('Y'), $cursor->addYear()],
            };
            $out[$key] = $label;
            $cursor = $next;
        }

        return $out;
    }
}
