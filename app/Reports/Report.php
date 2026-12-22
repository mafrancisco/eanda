<?php

namespace App\Reports;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * A report: its columns and one source of rows. The same source feeds the screen, the print view,
 * Excel and PDF, so they always show the same numbers.
 *
 * A source is either a query (paged and streamed by the database, for long lists) or an array of
 * rows already worked out (for short summaries built from several queries).
 */
abstract class Report
{
    public const FINANCIAL = 'financial';

    public const REPAIRS = 'repairs';

    public const INVENTORY = 'inventory';

    abstract public function key(): string;

    abstract public function title(): string;

    abstract public function group(): string;

    abstract public function description(): string;

    /** @return list<Column> */
    abstract public function columns(ReportFilters $f, User $user): array;

    /**
     * Rows as a query (each row's columns aliased to the column keys) or as a list of arrays.
     *
     * @return Builder|list<array<string, mixed>>
     */
    abstract public function source(ReportFilters $f, User $user): Builder|array;

    /**
     * Which filters this report reads, from: dates, branch, type, method, staff, status.
     *
     * @return list<string>
     */
    public function filters(): array
    {
        return ['dates', 'branch'];
    }

    /** The first day shown when no range is chosen. */
    public function defaultFrom(CarbonImmutable $today): CarbonImmutable
    {
        return $today->startOfMonth();
    }

    /** The permission that opens this report, on top of its group. */
    public function extraPermission(): ?string
    {
        return null;
    }

    public function permission(): string
    {
        return 'reports.'.$this->group();
    }

    public function visibleTo(User $user): bool
    {
        return $user->can($this->permission()) && ($this->extraPermission() === null || $user->can($this->extraPermission()));
    }

    /**
     * Extra figures shown under the table.
     *
     * @return list<array{label: string, value: string|int, type: string}>
     */
    public function summary(ReportFilters $f, User $user): array
    {
        return [];
    }

    /**
     * Warnings about the figures, such as costs that were never recorded.
     *
     * @return list<string>
     */
    public function notes(ReportFilters $f, User $user): array
    {
        return [];
    }

    /**
     * Turns one row from the source into display values, for labels the database cannot make.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function present(array $row): array
    {
        return $row;
    }
}
