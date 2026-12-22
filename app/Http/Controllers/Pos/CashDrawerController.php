<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CashDrawer;
use App\Services\BranchContext;
use App\Services\CashDrawerService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cash drawers. Cashiers see their own. Anyone who can reconcile sees every drawer in their branches.
 * Each action checks its own permission again in CashDrawerService.
 */
class CashDrawerController extends Controller
{
    public function __construct(private readonly CashDrawerService $drawers, private readonly BranchContext $context) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:open,closed,reconciled'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $user = $request->user();
        $branchId = $this->context->currentId($user);

        $rows = $this->visible($request)
            ->with(['cashier:id,name', 'branch:id,code,name'])
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($filters['from'] ?? null, fn (Builder $q, string $d) => $q->where('business_date', '>=', $d))
            ->when($filters['to'] ?? null, fn (Builder $q, string $d) => $q->where('business_date', '<=', $d))
            // Drawers that still need someone come first.
            ->orderByRaw("status IN ('open', 'closed') DESC")->orderByDesc('opened_at')
            ->paginate(20)->withQueryString()
            ->through(fn (CashDrawer $d) => [
                'id' => $d->id,
                'business_date' => $d->business_date->toDateString(),
                'cashier' => $d->cashier->name,
                'branch' => $d->branch->name,
                'status' => $d->status,
                'opened_at' => $d->opened_at->toIso8601String(),
                'closed_at' => $d->closed_at?->toIso8601String(),
                'opening_balance' => $d->opening_balance,
                'counted_cash' => $d->counted_cash,
                'variance' => $this->mayWatchVariance($request, $d) ? $d->variance : null,
                'mine' => $d->cashier_id === $user->id,
            ]);

        return Inertia::render('cash/drawers/Index', [
            'drawers' => $rows,
            'filters' => $filters,
            'seesAll' => $user->can('cash-drawer.reconcile'),
        ]);
    }

    public function show(Request $request, CashDrawer $drawer): Response
    {
        abort_unless($this->visible($request)->whereKey($drawer->id)->exists(), 404);
        $user = $request->user();
        $drawer->load(['cashier:id,name', 'branch:id,code,name', 'reconciler:id,name']);
        $watch = $this->mayWatchVariance($request, $drawer);
        $open = $drawer->status === CashDrawer::OPEN;
        $own = $drawer->cashier_id === $user->id;

        $movements = DB::table('cash_movements as m')
            ->leftJoin('payments as p', 'p.id', '=', 'm.payment_id')->leftJoin('refunds as r', 'r.id', '=', 'm.refund_id')->leftJoin('expenses as e', 'e.id', '=', 'm.expense_id')
            ->join('users as u', 'u.id', '=', 'm.created_by')
            ->where('m.cash_drawer_id', $drawer->id)->orderBy('m.id')
            ->get(['m.id', 'm.type', 'm.direction', 'm.amount', 'm.reason', 'm.created_at', 'u.name as by', 'p.payment_number', 'r.refund_number', 'e.expense_number', 'p.transaction_id as payment_transaction_id']);

        $until = $drawer->closed_at ?? now();
        $nonCash = DB::table('payments as p')->join('payment_methods as pm', 'pm.id', '=', 'p.payment_method_id')
            ->where('p.branch_id', $drawer->branch_id)->where('p.received_by', $drawer->cashier_id)->where('p.status', 'posted')
            ->where('pm.type', '!=', 'cash')->whereBetween('p.paid_at', [$drawer->opened_at, $until])
            ->groupBy('pm.name')->selectRaw('pm.name, COUNT(*) as count, SUM(p.amount) as total')->orderBy('pm.name')->get();

        return Inertia::render('cash/drawers/Show', [
            'drawer' => [
                'id' => $drawer->id,
                'status' => $drawer->status,
                'cashier' => $drawer->cashier->name,
                'branch' => $drawer->branch->name,
                'business_date' => $drawer->business_date->toDateString(),
                'opened_at' => $drawer->opened_at->toIso8601String(),
                'closed_at' => $drawer->closed_at?->toIso8601String(),
                'opening_balance' => $drawer->opening_balance,
                'counted_cash' => $drawer->counted_cash,
                // Expected cash and the variance are hidden from those who may not see them, until the drawer is closed for them.
                'expected_cash' => $watch ? ($open ? (string) $this->drawers->expected($drawer) : $drawer->expected_cash) : null,
                'variance' => $watch ? $drawer->variance : null,
                'close_note' => $drawer->close_note,
                'reconciled_by' => $drawer->reconciler?->name,
                'reconciled_at' => $drawer->reconciled_at?->toIso8601String(),
                'reconcile_note' => $drawer->reconcile_note,
            ],
            'movements' => $movements->map(fn ($m) => [
                'id' => $m->id,
                'type' => $m->type,
                'direction' => $m->direction,
                'amount' => $m->amount,
                'reason' => $m->reason,
                'ref' => $m->payment_number ?? $m->refund_number ?? $m->expense_number,
                'transaction_id' => $m->payment_transaction_id,
                'by' => $m->by,
                'at' => $m->created_at,
            ])->values(),
            'nonCash' => $nonCash->map(fn ($r) => ['method' => $r->name, 'count' => (int) $r->count, 'total' => (string) Money::of((string) $r->total)])->values(),
            'can' => [
                'move' => $open && $own && $user->can('cash-movements.record'),
                'close' => $open && ($own || $user->can('cash-drawer.reconcile')),
                'reconcile' => $drawer->status === CashDrawer::CLOSED && $user->can('cash-drawer.reconcile') && ($drawer->cashier_id !== $user->id || $user->can('branches.access-all')),
                'seeVariance' => $watch,
            ],
        ]);
    }

    public function open(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $request->user()->organization_id)->where('is_active', true)],
            'opening_balance' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
        ]);
        $branch = Branch::query()->whereKey($data['branch_id'])->firstOrFail();

        $this->drawers->open($request->user(), $branch, $data['opening_balance']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Drawer opened.')]);

        return back();
    }

    public function movement(Request $request, CashDrawer $drawer): RedirectResponse
    {
        abort_unless($this->visible($request)->whereKey($drawer->id)->exists(), 404);
        $data = $request->validate([
            'direction' => ['required', 'in:in,out'],
            'amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->drawers->manualMovement($request->user(), $drawer, $data['direction'], $data['amount'], $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['direction'] === 'in' ? __('Cash added.') : __('Cash taken out.')]);

        return back();
    }

    public function close(Request $request, CashDrawer $drawer): RedirectResponse
    {
        abort_unless($this->visible($request)->whereKey($drawer->id)->exists(), 404);
        $data = $request->validate([
            'counted_cash' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'close_note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->drawers->close($request->user(), $drawer, $data['counted_cash'], $data['close_note'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Drawer closed.')]);

        return back();
    }

    public function reconcile(Request $request, CashDrawer $drawer): RedirectResponse
    {
        abort_unless($this->visible($request)->whereKey($drawer->id)->exists(), 404);
        $data = $request->validate(['reconcile_note' => ['nullable', 'string', 'max:500']]);

        $this->drawers->reconcile($request->user(), $drawer, $data['reconcile_note'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Drawer reconciled.')]);

        return back();
    }

    /** @return Builder<CashDrawer> */
    private function visible(Request $request): Builder
    {
        $user = $request->user();

        return CashDrawer::query()->when(! $user->can('cash-drawer.reconcile'), fn (Builder $q) => $q->where('cashier_id', $user->id));
    }

    private function mayWatchVariance(Request $request, CashDrawer $drawer): bool
    {
        $user = $request->user();

        return $user->can('cash-drawer.reconcile') || ($user->can('cash-drawer.view-variance') && $drawer->cashier_id === $user->id);
    }
}
