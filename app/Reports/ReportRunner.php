<?php

namespace App\Reports;

use App\Models\User;
use App\Support\Money;
use App\Support\MovingAverage;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Runs a report the same way for every output: a page of rows for the screen, every row for print,
 * Excel and PDF, and totals worked out over all rows, never just the page shown.
 */
final class ReportRunner
{
    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function page(Report $report, ReportFilters $f, User $user, int $page, int $perPage = 50): array
    {
        $source = $report->source($f, $user);
        $columns = $report->columns($f, $user);

        if ($source instanceof Builder) {
            $total = $this->count($source);
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min(max(1, $page), $lastPage);
            $rows = (clone $source)->forPage($page, $perPage)->get()->map(fn ($r) => $this->normalize($report, $f, $columns, (array) $r))->all();
        } else {
            $total = count($source);
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min(max(1, $page), $lastPage);
            $rows = array_map(fn (array $r) => $this->normalize($report, $f, $columns, $r), array_slice($source, ($page - 1) * $perPage, $perPage));
        }

        return ['rows' => array_values($rows), 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $lastPage];
    }

    /** Every row, one at a time, so a long export never holds the whole report in memory. @return Generator<int, array<string, mixed>> */
    public function rows(Report $report, ReportFilters $f, User $user): Generator
    {
        $source = $report->source($f, $user);
        $columns = $report->columns($f, $user);

        foreach ($source instanceof Builder ? $source->cursor() : $source as $row) {
            yield $this->normalize($report, $f, $columns, (array) $row);
        }
    }

    public function total(Report $report, ReportFilters $f, User $user): int
    {
        $source = $report->source($f, $user);

        return $source instanceof Builder ? $this->count($source) : count($source);
    }

    /**
     * Sums of the columns marked for totals, over every row.
     *
     * @return array<string, string|int>
     */
    public function totals(Report $report, ReportFilters $f, User $user): array
    {
        $columns = array_values(array_filter($report->columns($f, $user), fn (Column $c) => $c->total));
        if ($columns === []) {
            return [];
        }

        $source = $report->source($f, $user);
        $totals = [];

        if ($source instanceof Builder) {
            // Column keys are literal strings written in each report's code, never taken from the request.
            $select = implode(', ', array_map(fn (Column $c): string => 'COALESCE(SUM(`r`.`'.$c->key.'`), 0) AS `'.$c->key.'`', $columns));
            $row = (array) DB::query()->fromSub($source, 'r')->selectRaw($select)->first();
            foreach ($columns as $c) {
                $totals[$c->key] = $this->number($c, (string) ($row[$c->key] ?? '0'));
            }

            return $totals;
        }

        foreach ($columns as $c) {
            $sum = '0';
            foreach ($source as $row) {
                $sum = bcadd($sum, MovingAverage::num((string) ($row[$c->key] ?? '0')), 4);
            }
            $totals[$c->key] = $this->number($c, $sum);
        }

        return $totals;
    }

    private function count(Builder $source): int
    {
        return (int) DB::query()->fromSub($source, 'r')->count();
    }

    /**
     * @param  list<Column>  $columns
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalize(Report $report, ReportFilters $f, array $columns, array $row): array
    {
        $row = $report->present($row);
        $out = [];

        foreach ($columns as $c) {
            $value = $row[$c->key] ?? null;
            $out[$c->key] = match (true) {
                $value === null => null,
                $c->isNumeric() => $this->number($c, (string) $value),
                $c->type === Column::DATETIME => CarbonImmutable::parse((string) $value, 'UTC')->setTimezone($f->timezone)->format('Y-m-d H:i'),
                $c->type === Column::DATE => substr((string) $value, 0, 10),
                default => (string) $value,
            };
        }

        return $out;
    }

    private function number(Column $c, string $value): string|int
    {
        return match ($c->type) {
            Column::INT => (int) round((float) $value),
            Column::MONEY => (string) Money::of(MovingAverage::num($value === '' ? '0' : $value)),
            default => MovingAverage::round(MovingAverage::num($value === '' ? '0' : $value), 1),
        };
    }
}
