<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\PurchaseOrderRequest;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\BranchContext;
use App\Services\PurchaseOrderService;
use App\Services\StockReceivingService;
use App\Support\MovingAverage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Purchase orders. Reading needs suppliers.view. Each action has its own permission and branch
 * check in the routes and in PurchaseOrderService.
 */
class PurchaseOrderController extends Controller
{
    public function __construct(
        private readonly BranchContext $context,
        private readonly PurchaseOrderService $orders,
        private readonly StockReceivingService $receiving,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:draft,pending_approval,ordered,partially_received,received,cancelled'],
            'payment' => ['nullable', 'in:unpaid,partial,paid'],
        ]);
        $user = $request->user();
        $branchId = $this->context->currentId($user);

        $rows = PurchaseOrder::query()
            ->with(['supplier:id,name', 'branch:id,code,name'])
            ->withCount('items')
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where(fn (Builder $q) => $q
                ->where('po_number', 'like', "%{$s}%")->orWhereHas('supplier', fn (Builder $q) => $q->where('name', 'like', "%{$s}%"))))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($filters['payment'] ?? null, fn (Builder $q, string $s) => $q->where('payment_status', $s))
            // Orders that still need someone to act come first.
            ->orderByRaw("status IN ('pending_approval', 'ordered', 'partially_received', 'draft') DESC")->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (PurchaseOrder $o) => [
                'id' => $o->id,
                'po_number' => $o->po_number,
                'status' => $o->status,
                'payment_status' => $o->payment_status,
                'supplier' => $o->supplier->name,
                'branch' => $o->branch->name,
                'lines' => $o->items_count,
                'grand_total' => $o->grand_total,
                'expected_at' => $o->expected_at?->toDateString(),
                'at' => $o->created_at->toIso8601String(),
            ]);

        return Inertia::render('purchasing/orders/Index', [
            'orders' => $rows,
            'filters' => $filters,
            'can' => ['create' => $user->can('purchase-orders.create')],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('purchasing/orders/Form', [
            'order' => null,
            'branches' => $this->context->available($user)->map(fn ($b) => ['value' => $b->id, 'label' => "{$b->name} ({$b->code})"])->values(),
            'currentBranchId' => $this->context->currentId($user),
            'suppliers' => $this->supplierOptions(),
        ]);
    }

    public function store(PurchaseOrderRequest $request): RedirectResponse
    {
        $order = $this->orders->create($request->user(), $request->branch(), $request->orderHeader(), $request->validated('items'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft saved.')]);

        return to_route('purchasing.orders.show', $order);
    }

    public function edit(Request $request, PurchaseOrder $order): Response|RedirectResponse
    {
        abort_unless($request->user()->can('purchase-orders.create'), 403);

        if ($order->status !== PurchaseOrder::DRAFT) {
            return to_route('purchasing.orders.show', $order);
        }

        $order->load(['items.product:id,sku,name,unit', 'branch:id,code,name']);

        return Inertia::render('purchasing/orders/Form', [
            'order' => [
                'id' => $order->id,
                'po_number' => $order->po_number,
                'branch_id' => $order->branch_id,
                'branch' => $order->branch->name,
                'supplier_id' => $order->supplier_id,
                'expected_at' => $order->expected_at?->toDateString(),
                'notes' => $order->notes,
                'decision_note' => $order->decision_note,
                'items' => $order->items->map(fn (PurchaseOrderItem $i) => [
                    'product_id' => $i->product_id,
                    'sku' => $i->product->sku,
                    'name' => $i->product->name,
                    'unit' => $i->product->unit,
                    'on_hand' => null,
                    'quantity' => $i->quantity_ordered,
                    'unit_cost' => $i->unit_cost,
                ])->values(),
            ],
            'branches' => [],
            'currentBranchId' => $order->branch_id,
            'suppliers' => $this->supplierOptions($order->supplier_id),
        ]);
    }

    public function update(PurchaseOrderRequest $request, PurchaseOrder $order): RedirectResponse
    {
        $this->orders->update($request->user(), $order, $request->orderHeader(), $request->validated('items'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft saved.')]);

        return to_route('purchasing.orders.show', $order);
    }

    public function show(Request $request, PurchaseOrder $order): Response
    {
        $order->load(['supplier:id,name', 'branch:id,code,name', 'creator:id,name', 'approver:id,name', 'items.product:id,sku,name,unit',
            'receipts' => fn ($q) => $q->with('receiver:id,name')->orderBy('received_at'),
            'payments' => fn ($q) => $q->with('payer:id,name')->orderBy('paid_at'),
        ]);
        $user = $request->user();
        $mine = $user->canAccessBranch($order->branch_id);
        $status = $order->status;
        $balance = bcsub(MovingAverage::num((string) $order->grand_total), MovingAverage::num((string) $order->amount_paid), 2);

        return Inertia::render('purchasing/orders/Show', [
            'order' => [
                'id' => $order->id,
                'po_number' => $order->po_number,
                'status' => $status,
                'payment_status' => $order->payment_status,
                'supplier' => $order->supplier_snapshot['name'] ?? $order->supplier->name,
                'supplier_phone' => $order->supplier_snapshot['phone'] ?? null,
                'payment_terms' => $order->supplier_snapshot['payment_terms'] ?? null,
                'branch' => $order->branch->name,
                'expected_at' => $order->expected_at?->toDateString(),
                'notes' => $order->notes,
                'decision_note' => $order->decision_note,
                'created_by' => $order->creator->name,
                'created_at' => $order->created_at->toIso8601String(),
                'ordered_at' => $order->ordered_at?->toIso8601String(),
                'approved_by' => $order->approver?->name,
                'grand_total' => $order->grand_total,
                'amount_paid' => $order->amount_paid,
                'balance' => $balance,
                'items' => $order->items->map(fn (PurchaseOrderItem $i) => [
                    'id' => $i->id,
                    'sku' => $i->product->sku,
                    'name' => $i->product->name,
                    'ordered' => $i->quantity_ordered,
                    'received' => $i->quantity_received,
                    'remaining' => $i->remaining(),
                    'unit_cost' => $i->unit_cost,
                    'line_total' => $i->line_total,
                ])->values(),
                'receipts' => $order->receipts->map(fn (PurchaseReceipt $r) => [
                    'id' => $r->id,
                    'receipt_number' => $r->receipt_number,
                    'supplier_invoice_no' => $r->supplier_invoice_no,
                    'by' => $r->receiver->name,
                    'at' => $r->received_at->toIso8601String(),
                ])->values(),
                'payments' => $order->payments->map(fn (SupplierPayment $p) => [
                    'id' => $p->id,
                    'amount' => $p->amount,
                    'method' => SupplierPayment::METHODS[$p->method] ?? $p->method,
                    'reference_no' => $p->reference_no,
                    'notes' => $p->notes,
                    'by' => $p->payer->name,
                    'at' => $p->paid_at->toIso8601String(),
                ])->values(),
            ],
            'methods' => collect(SupplierPayment::METHODS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'can' => [
                'edit' => $status === PurchaseOrder::DRAFT && $mine && $user->can('purchase-orders.create'),
                'submit' => $status === PurchaseOrder::DRAFT && $mine && $user->can('purchase-orders.create'),
                'decide' => $status === PurchaseOrder::PENDING_APPROVAL && $mine && $user->can('purchase-orders.approve'),
                'ownOrder' => $order->created_by === $user->id && ! $user->can('branches.access-all'),
                'cancel' => $mine && match ($status) {
                    PurchaseOrder::DRAFT, PurchaseOrder::PENDING_APPROVAL => $user->can('purchase-orders.create'),
                    PurchaseOrder::ORDERED => $user->can('purchase-orders.approve'),
                    default => false,
                },
                'receive' => in_array($status, PurchaseOrder::RECEIVABLE, true) && $mine && $user->can('purchase-orders.receive'),
                'close' => $status === PurchaseOrder::PARTIALLY_RECEIVED && $mine && $user->can('purchase-orders.approve'),
                'pay' => in_array($status, PurchaseOrder::PAYABLE, true) && $mine && $user->can('supplier-payments.record') && bccomp($balance, '0', 2) > 0,
            ],
        ]);
    }

    public function submit(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $placed = $this->orders->submit($request->user(), $order);

        return $this->done($placed->status === PurchaseOrder::PENDING_APPROVAL ? __('Sent for approval.') : __('Order placed.'));
    }

    public function approve(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $this->orders->approve($request->user(), $order);

        return $this->done(__('Order approved and placed.'));
    }

    public function reject(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $this->orders->reject($request->user(), $order, $data['note']);

        return $this->done(__('Order sent back to draft.'));
    }

    public function cancel(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->orders->cancel($request->user(), $order, $data['note'] ?? null);

        return $this->done(__('Order cancelled.'));
    }

    public function close(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $this->orders->close($request->user(), $order, $data['note']);

        return $this->done(__('Order closed. What arrived stays in stock.'));
    }

    public function receive(Request $request, PurchaseOrder $order): RedirectResponse
    {
        abort_unless($request->user()->can('purchase-orders.receive'), 403);

        $data = $request->validate([
            'supplier_invoice_no' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'max:100'],
            'lines.*.quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'lines.*.unit_cost' => ['nullable', 'decimal:0,4', 'min:0', 'max:9999999999'],
        ]);
        $receipt = $this->receiving->receiveOrder($request->user(), $order, $data['lines'], $data['supplier_invoice_no'] ?? null, $data['notes'] ?? null);

        return $this->done(__('Goods received as :number.', ['number' => $receipt->receipt_number]));
    }

    public function pay(Request $request, PurchaseOrder $order): RedirectResponse
    {
        abort_unless($request->user()->can('supplier-payments.record'), 403);

        $data = $request->validate([
            'amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999'],
            'method' => ['required', Rule::in(array_keys(SupplierPayment::METHODS))],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->orders->recordPayment($request->user(), $order, [
            'amount' => (string) $data['amount'],
            'method' => (string) $data['method'],
            'reference_no' => $data['reference_no'] ?? null,
            'paid_at' => $data['paid_at'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        return $this->done(__('Payment recorded.'));
    }

    /** @return array<int, array{value: int, label: string}> */
    private function supplierOptions(?int $keep = null): array
    {
        return Supplier::query()->where(fn (Builder $q) => $q->where('is_active', true)->when($keep, fn (Builder $q, int $id) => $q->orWhere('id', $id)))
            ->orderBy('name')->get(['id', 'name'])->map(fn (Supplier $s) => ['value' => $s->id, 'label' => $s->name])->values()->all();
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
