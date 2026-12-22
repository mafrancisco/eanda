<?php

namespace App\Reports\Financial;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Metrics;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Support\Money;
use Illuminate\Database\Query\Builder;

/** Posted expenses in the range, with a total per category underneath. Voided expenses are left out. */
class ExpenseReport extends Report
{
    public function key(): string
    {
        return 'expenses';
    }

    public function title(): string
    {
        return 'Expense report';
    }

    public function group(): string
    {
        return self::FINANCIAL;
    }

    public function description(): string
    {
        return 'Every posted expense, with totals by category.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'method', 'staff'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::date('date', 'Date'),
            Column::text('number', 'Expense'),
            Column::text('category', 'Category'),
            Column::text('payee', 'Payee'),
            Column::text('description', 'Notes'),
            Column::text('method', 'Paid by'),
            Column::text('branch', 'Branch'),
            Column::text('by', 'Recorded by'),
            Column::money('amount', 'Amount'),
        ];
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        return Metrics::expensesQuery($f)
            ->join('expense_categories as c', 'c.id', '=', 'e.expense_category_id')->join('payment_methods as m', 'm.id', '=', 'e.payment_method_id')
            ->join('branches as b', 'b.id', '=', 'e.branch_id')->join('users as u', 'u.id', '=', 'e.created_by')
            ->orderBy('e.expense_date')->orderBy('e.id')
            ->selectRaw('e.expense_date AS date, e.expense_number AS number, c.name AS category, e.payee AS payee, e.description AS description,
                m.name AS method, b.name AS branch, u.name AS `by`, e.amount AS amount');
    }

    public function summary(ReportFilters $f, User $user): array
    {
        /** @var list<array{label: string, value: string|int, type: string}> */
        return Metrics::expensesQuery($f)->join('expense_categories as c', 'c.id', '=', 'e.expense_category_id')
            ->selectRaw('c.name AS name, SUM(e.amount) AS total')->groupBy('c.name')->orderByDesc('total')->get()
            ->map(fn ($r) => ['label' => (string) $r->name, 'value' => (string) Money::of((string) $r->total), 'type' => 'money'])->values()->all();
    }
}
