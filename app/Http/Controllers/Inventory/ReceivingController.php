<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\ReceiveStockRequest;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\Supplier;
use App\Services\BranchContext;
use App\Services\StockReceivingService;
use App\Support\MovingAverage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Goods received into a branch. Reading needs inventory.history, receiving needs inventory.receive. */
class ReceivingController extends Controller
{
    public function __construct(private readonly BranchContext $context) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $user = $request->user();
        $showCost = $user->can('products.view-cost');
        $branchId = $this->context->currentId($user);
        $timezone = $user->organization->timezone;

        $receipts = PurchaseReceipt::query()
            ->with(['supplier:id,name', 'receiver:id,name', 'branch:id,code'])
            ->withSum('items as units', 'quantity')
            ->addSelect(['value' => PurchaseReceiptItem::query()->selectRaw('SUM(quantity * unit_cost)')->whereColumn('purchase_receipt_id', 'purchase_receipts.id')])
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where(fn (Builder $q) => $q
                ->where('receipt_number', 'like', "%{$s}%")->orWhere('supplier_invoice_no', 'like', "%{$s}%")))
            ->when($filters['from'] ?? null, fn (Builder $q, string $d) => $q->where('received_at', '>=', now($timezone)->parse($d)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, string $d) => $q->where('received_at', '<=', now($timezone)->parse($d)->endOfDay()->utc()))
            ->orderByDesc('id')->paginate(20)->withQueryString()
            ->through(fn (PurchaseReceipt $r) => [
                'id' => $r->id,
                'receipt_number' => $r->receipt_number,
                'received_at' => $r->received_at->toIso8601String(),
                'branch' => $r->branch->code,
                'supplier' => $r->supplier?->name,
                'supplier_invoice_no' => $r->supplier_invoice_no,
                'reason' => $r->reason,
                'units' => (int) $r->getAttribute('units'),
                'value' => $showCost ? bcadd(MovingAverage::num((string) ($r->getAttribute('value') ?? '0')), '0', 2) : null,
                'by' => $r->receiver->name,
            ]);

        return Inertia::render('inventory/receiving/Index', [
            'receipts' => $receipts,
            'filters' => $filters,
            'can' => ['receive' => $user->can('inventory.receive'), 'cost' => $showCost],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('inventory/receiving/Create', [
            'branches' => $this->context->available($user)->map(fn ($b) => ['value' => $b->id, 'label' => "{$b->name} ({$b->code})"])->values(),
            'currentBranchId' => $this->context->currentId($user),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn (Supplier $s) => ['value' => $s->id, 'label' => $s->name])->values(),
        ]);
    }

    public function store(ReceiveStockRequest $request, StockReceivingService $receiving): RedirectResponse
    {
        $receipt = $receiving->receive($request->user(), $request->branch(), $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Stock received.')]);

        return to_route('inventory.receiving.show', $receipt);
    }

    public function show(Request $request, PurchaseReceipt $receipt): Response
    {
        $receipt->load(['supplier:id,name', 'receiver:id,name', 'branch:id,code,name', 'items.product:id,sku,name,unit']);
        $showCost = $request->user()->can('products.view-cost');

        return Inertia::render('inventory/receiving/Show', [
            'receipt' => [
                'id' => $receipt->id,
                'receipt_number' => $receipt->receipt_number,
                'received_at' => $receipt->received_at->toIso8601String(),
                'branch' => $receipt->branch->name,
                'supplier' => $receipt->supplier?->name,
                'supplier_invoice_no' => $receipt->supplier_invoice_no,
                'reason' => $receipt->reason,
                'notes' => $receipt->notes,
                'by' => $receipt->receiver->name,
                'items' => $receipt->items->map(fn (PurchaseReceiptItem $i) => [
                    'id' => $i->id,
                    'sku' => $i->product->sku,
                    'name' => $i->product->name,
                    'quantity' => $i->quantity,
                    'unit_cost' => $showCost ? $i->unit_cost : null,
                    'line_total' => $showCost ? MovingAverage::round(bcmul(MovingAverage::num($i->quantity), MovingAverage::num((string) $i->unit_cost), 6), 2) : null,
                ])->values(),
            ],
            'can' => ['cost' => $showCost],
        ]);
    }
}
