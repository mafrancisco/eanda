<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\BranchContext;
use App\Services\CashDrawerService;
use App\Services\TransactionReversalService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Transactions and their receipts. Managers (anyone who can void) see every transaction in their
 * branches. Cashiers see only the ones they rang up.
 */
class TransactionController extends Controller
{
    public function __construct(
        private readonly BranchContext $context,
        private readonly CashDrawerService $drawers,
        private readonly TransactionReversalService $reversals,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:open,completed,voided'],
            'payment' => ['nullable', 'in:unpaid,partial,paid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $user = $request->user();
        $branchId = $this->context->currentId($user);

        $rows = $this->visible($user)
            ->with(['customer:id,full_name', 'cashier:id,name', 'branch:id,code,name'])
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where(fn (Builder $q) => $q
                ->where('transaction_number', 'like', "%{$s}%")->orWhereHas('customer', fn (Builder $q) => $q->where('full_name', 'like', "%{$s}%"))))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when(($filters['payment'] ?? null) === 'unpaid', fn (Builder $q) => $q->where('status', '!=', Transaction::VOIDED)->where('amount_paid', 0)->where('grand_total', '>', 0))
            ->when(($filters['payment'] ?? null) === 'partial', fn (Builder $q) => $q->where('status', '!=', Transaction::VOIDED)->where('amount_paid', '>', 0)->where('balance', '>', 0))
            ->when(($filters['payment'] ?? null) === 'paid', fn (Builder $q) => $q->where('status', '!=', Transaction::VOIDED)->where('balance', 0))
            ->when($filters['from'] ?? null, fn (Builder $q, string $d) => $q->where('transacted_at', '>=', $d))
            ->when($filters['to'] ?? null, fn (Builder $q, string $d) => $q->where('transacted_at', '<', Carbon::parse($d)->addDay()->toDateString()))
            ->orderByDesc('transacted_at')->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (Transaction $t) => [
                'id' => $t->id,
                'transaction_number' => $t->transaction_number,
                'type' => $t->type,
                'status' => $t->status,
                'customer' => $t->customer?->full_name,
                'cashier' => $t->cashier->name,
                'branch' => $t->branch->name,
                'grand_total' => $t->grand_total,
                'amount_paid' => $t->amount_paid,
                'balance' => $t->balance,
                'at' => $t->transacted_at->toIso8601String(),
            ]);

        return Inertia::render('transactions/Index', [
            'transactions' => $rows,
            'filters' => $filters,
            'seesAll' => $user->can('transactions.void'),
        ]);
    }

    /** What customers still owe, oldest first. */
    public function balances(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'older_than' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ]);
        $user = $request->user();
        $branchId = $this->context->currentId($user);

        $owing = $this->visible($user)->where('status', '!=', Transaction::VOIDED)->where('balance', '>', 0)
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where(fn (Builder $q) => $q
                ->where('transaction_number', 'like', "%{$s}%")->orWhereHas('customer', fn (Builder $q) => $q->where('full_name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"))))
            ->when(isset($filters['older_than']), fn (Builder $q) => $q->where('transacted_at', '<=', now()->subDays((int) $filters['older_than'])));

        $total = Money::of((string) (clone $owing)->sum('balance'));
        $count = (clone $owing)->count();

        $rows = $owing->with(['customer:id,full_name,phone', 'branch:id,code,name'])->orderBy('transacted_at')->orderBy('id')
            ->paginate(20)->withQueryString()
            ->through(fn (Transaction $t) => [
                'id' => $t->id,
                'transaction_number' => $t->transaction_number,
                'type' => $t->type,
                'status' => $t->status,
                'customer' => $t->customer?->full_name,
                'phone' => $t->customer?->phone,
                'branch' => $t->branch->name,
                'grand_total' => $t->grand_total,
                'amount_paid' => $t->amount_paid,
                'balance' => $t->balance,
                'days' => (int) $t->transacted_at->diffInDays(now()),
                'at' => $t->transacted_at->toIso8601String(),
                'repair_job_id' => $t->repair_job_id,
            ]);

        return Inertia::render('transactions/Balances', [
            'balances' => $rows,
            'filters' => $filters,
            'summary' => ['count' => $count, 'total' => (string) $total],
            'canPay' => $user->can('payments.accept'),
        ]);
    }

    public function show(Request $request, Transaction $transaction): Response
    {
        abort_unless($this->visible($request->user())->whereKey($transaction->id)->exists(), 404);

        $transaction->load(['items', 'payments.method', 'payments.receiver:id,name', 'customer:id,customer_code,full_name,phone', 'cashier:id,name', 'branch:id,code,name', 'void.voider:id,name', 'void.authorizer:id,name', 'refunds.method', 'refunds.authorizer:id,name']);
        $returnable = $this->reversals->returnable($transaction);
        $soldGoods = $transaction->status === Transaction::COMPLETED && $transaction->type !== 'repair';
        $user = $request->user();

        return Inertia::render('transactions/Show', [
            'transaction' => [
                'id' => $transaction->id,
                'transaction_number' => $transaction->transaction_number,
                'type' => $transaction->type,
                'status' => $transaction->status,
                'branch' => $transaction->branch->name,
                'cashier' => $transaction->cashier->name,
                'customer' => $transaction->customer ? $transaction->customer->only(['id', 'customer_code', 'full_name', 'phone']) : null,
                'at' => $transaction->transacted_at->toIso8601String(),
                'subtotal' => $transaction->subtotal,
                'discount_total' => $transaction->discount_total,
                'tax_total' => $transaction->tax_total,
                'grand_total' => $transaction->grand_total,
                'amount_paid' => $transaction->amount_paid,
                'refunded_total' => $transaction->refunded_total,
                'balance' => $transaction->balance,
                'discount_reason' => $transaction->discount_reason,
                'notes' => $transaction->notes,
                'repair_job_id' => $transaction->repair_job_id,
                'prices_include_tax' => (bool) ($transaction->business_snapshot['prices_tax_inclusive'] ?? true),
                'items' => $transaction->items->map(fn (TransactionItem $i) => [
                    'id' => $i->id,
                    'description' => $i->description,
                    'sku' => $i->sku_snapshot,
                    'quantity' => $i->quantity,
                    'unit_price' => $i->unit_price,
                    'discount_amount' => $i->discount_amount,
                    'tax_amount' => $i->tax_amount,
                    'line_total' => $i->line_total,
                    'returnable' => $soldGoods ? ($returnable[$i->id] ?? 0) : 0,
                ])->values(),
                'payments' => $transaction->payments->sortBy('id')->map(fn (Payment $p) => [
                    'id' => $p->id,
                    'payment_number' => $p->payment_number,
                    'method' => $p->method->name,
                    'amount' => $p->amount,
                    'tendered' => $p->tendered,
                    'change_given' => $p->change_given,
                    'reference_no' => $p->reference_no,
                    'status' => $p->status,
                    'by' => $p->receiver->name,
                    'at' => $p->paid_at->toIso8601String(),
                ])->values(),
                'returned_total' => $transaction->returned_total,
                'overpaid' => (string) $transaction->overpaid(),
                'refunds' => $transaction->refunds->sortBy('id')->map(fn (Refund $r) => [
                    'id' => $r->id,
                    'refund_number' => $r->refund_number,
                    'method' => $r->method->name,
                    'amount' => $r->amount,
                    'reason' => $r->reason,
                    'authorized_by' => $r->authorizer->name,
                    'is_void' => $r->transaction_void_id !== null,
                    'at' => $r->refunded_at->toIso8601String(),
                ])->values(),
                'void' => $transaction->void ? [
                    'reason' => $transaction->void->reason,
                    'by' => $transaction->void->voider->name,
                    'authorized_by' => $transaction->void->authorizer->name,
                    'at' => $transaction->void->voided_at->toIso8601String(),
                ] : null,
            ],
            'methods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort_order')->get()
                ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name, 'is_cash' => $m->isCash(), 'requires_reference' => $m->requires_reference])->values(),
            'drawerOpen' => $this->drawers->openFor($user, $transaction->branch_id) !== null,
            'can' => [
                'pos' => $user->can('pos.use'),
                // The first print needs only transactions.view. Copies of a printed document need the reprint right.
                'void' => $transaction->status === Transaction::COMPLETED && $transaction->type !== 'repair'
                    && ! Money::of((string) $transaction->refunded_total)->isPositive() && ! Money::of((string) $transaction->returned_total)->isPositive(),
                'refund' => $transaction->status !== Transaction::VOIDED
                    && ($transaction->overpaid()->isPositive() || ($soldGoods && $returnable->sum() > 0 && Money::of((string) $transaction->amount_paid)->sub((string) $transaction->refunded_total)->isPositive())),
                'selfVoid' => $user->can('transactions.void'),
                'selfRefund' => $user->can('refunds.process'),
                'print' => $transaction->first_printed_at === null || $user->can('transactions.reprint'),
                'pay' => $transaction->status !== Transaction::VOIDED && Money::of((string) $transaction->balance)->isPositive()
                    && $user->can('payments.accept') && $user->canAccessBranch($transaction->branch_id),
            ],
        ]);
    }

    /** @return Builder<Transaction> */
    private function visible(User $user): Builder
    {
        return Transaction::query()->when(! $user->can('transactions.void'), fn (Builder $q) => $q->where('cashier_id', $user->id));
    }
}
