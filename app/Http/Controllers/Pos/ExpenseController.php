<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Services\BranchContext;
use App\Services\CashDrawerService;
use App\Services\ExpenseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Expenses. Anyone who can approve sees every expense in their branches. Others see the ones they recorded. */
class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenses,
        private readonly BranchContext $context,
        private readonly CashDrawerService $drawers,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:posted,voided'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $user = $request->user();
        $branch = $this->context->current($user);

        $rows = $this->visible($request)
            ->with(['category:id,name', 'method:id,name', 'creator:id,name', 'branch:id,name'])
            ->when($branch, fn (Builder $q, Branch $b) => $q->where('branch_id', $b->id))
            ->when($filters['category'] ?? null, fn (Builder $q, int $c) => $q->where('expense_category_id', $c))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where(fn (Builder $q) => $q->where('payee', 'like', "%{$s}%")->orWhere('expense_number', 'like', "%{$s}%")->orWhere('description', 'like', "%{$s}%")))
            ->when($filters['from'] ?? null, fn (Builder $q, string $d) => $q->where('expense_date', '>=', $d))
            ->when($filters['to'] ?? null, fn (Builder $q, string $d) => $q->where('expense_date', '<=', $d))
            ->orderByDesc('expense_date')->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (Expense $e) => [
                'id' => $e->id,
                'expense_number' => $e->expense_number,
                'category' => $e->category->name,
                'payee' => $e->payee,
                'description' => $e->description,
                'amount' => $e->amount,
                'method' => $e->method->name,
                'expense_date' => $e->expense_date->toDateString(),
                'status' => $e->status,
                'void_reason' => $e->void_reason,
                'has_receipt' => $e->receipt_path !== null,
                'by' => $e->creator->name,
                'branch' => $e->branch->name,
            ]);

        return Inertia::render('cash/expenses/Index', [
            'expenses' => $rows,
            'filters' => $filters,
            'branch' => $branch ? ['id' => $branch->id, 'name' => $branch->name] : null,
            'categories' => ExpenseCategory::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn (ExpenseCategory $c) => ['value' => $c->id, 'label' => $c->name])->values(),
            'methods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort_order')->get()->map(fn (PaymentMethod $m) => ['value' => $m->id, 'label' => $m->name, 'is_cash' => $m->isCash()])->values(),
            'drawerOpen' => $branch !== null && $this->drawers->openFor($user, $branch->id) !== null,
            'can' => ['approve' => $user->can('expenses.approve')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $org = $request->user()->organization_id;
        $data = $request->validate([
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $org)->where('is_active', true)],
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('organization_id', $org)],
            'amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'expense_date' => ['required', 'date', 'before_or_equal:today'],
            'payee' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('organization_id', $org)],
            'receipt' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
        ]);
        $branch = Branch::query()->whereKey($data['branch_id'])->firstOrFail();

        $expense = $this->expenses->record($request->user(), $branch, [
            'expense_category_id' => (int) $data['expense_category_id'],
            'amount' => (string) $data['amount'],
            'expense_date' => (string) $data['expense_date'],
            'payee' => (string) $data['payee'],
            'description' => $data['description'] ?? null,
            'payment_method_id' => (int) $data['payment_method_id'],
        ], $request->file('receipt'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Expense :number recorded.', ['number' => $expense->expense_number])]);

        return back();
    }

    public function void(Request $request, Expense $expense): RedirectResponse
    {
        abort_unless($this->visible($request)->whereKey($expense->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->expenses->void($request->user(), $expense, $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Expense voided.')]);

        return back();
    }

    public function receipt(Request $request, Expense $expense): StreamedResponse
    {
        abort_unless($this->visible($request)->whereKey($expense->id)->exists() && $expense->receipt_path !== null, 404);
        abort_unless(Storage::disk(ExpenseService::RECEIPT_DISK)->exists($expense->receipt_path), 404);

        return Storage::disk(ExpenseService::RECEIPT_DISK)->response($expense->receipt_path, null, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return Builder<Expense> */
    private function visible(Request $request): Builder
    {
        $user = $request->user();

        return Expense::query()->when(! $user->can('expenses.approve'), fn (Builder $q) => $q->where('created_by', $user->id));
    }
}
