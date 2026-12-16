<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\AdjustmentReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\AdjustmentRequest;
use App\Models\InventoryAdjustment;
use App\Models\InventoryAdjustmentItem;
use App\Services\BranchContext;
use App\Services\StockAdjustmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Stock adjustments, damages and returns. Reading needs inventory.history. */
class AdjustmentController extends Controller
{
    public function __construct(private readonly BranchContext $context, private readonly StockAdjustmentService $adjustments) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'reason' => ['nullable', Rule::enum(AdjustmentReason::class)],
        ]);
        $user = $request->user();
        $branchId = $this->context->currentId($user);

        $rows = InventoryAdjustment::query()
            ->with(['requester:id,name', 'branch:id,code'])
            ->withCount('items')
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where('adjustment_number', 'like', "%{$s}%"))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($filters['reason'] ?? null, fn (Builder $q, string $r) => $q->where('reason', $r))
            // Pending requests first, because they are waiting on someone.
            ->orderByRaw("status = 'pending' DESC")->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (InventoryAdjustment $a) => [
                'id' => $a->id,
                'adjustment_number' => $a->adjustment_number,
                'reason' => ['value' => $a->reason->value, 'label' => $a->reason->label()],
                'status' => $a->status,
                'branch' => $a->branch->code,
                'lines' => $a->items_count,
                'by' => $a->requester->name,
                'at' => $a->created_at->toIso8601String(),
            ]);

        return Inertia::render('inventory/adjustments/Index', [
            'adjustments' => $rows,
            'filters' => $filters,
            'reasons' => $this->reasonOptions($request),
            'can' => ['create' => $this->creatableReasons($request) !== []],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();
        abort_if($this->creatableReasons($request) === [], 403);

        return Inertia::render('inventory/adjustments/Create', [
            'branches' => $this->context->available($user)->map(fn ($b) => ['value' => $b->id, 'label' => "{$b->name} ({$b->code})"])->values(),
            'currentBranchId' => $this->context->currentId($user),
            'reasons' => collect($this->creatableReasons($request))->map(fn (AdjustmentReason $r) => [
                'value' => $r->value, 'label' => $r->label(), 'direction' => $r->direction(), 'needs_approval' => $r->requiresApproval(),
            ])->values(),
            'can' => ['cost' => $user->can('products.view-cost')],
        ]);
    }

    public function store(AdjustmentRequest $request): RedirectResponse
    {
        $adjustment = $this->adjustments->record($request->user(), $request->branch(), $request->reason(), $request->validated('items'), $request->validated('notes'));

        Inertia::flash('toast', ['type' => 'success', 'message' => $adjustment->status === InventoryAdjustment::PENDING
            ? __('Request sent for approval.')
            : __('Stock updated.')]);

        return to_route('inventory.adjustments.show', $adjustment);
    }

    public function show(Request $request, InventoryAdjustment $adjustment): Response
    {
        $adjustment->load(['requester:id,name', 'approver:id,name', 'branch:id,code,name', 'items.product:id,sku,name']);
        $user = $request->user();
        $pending = $adjustment->status === InventoryAdjustment::PENDING;

        return Inertia::render('inventory/adjustments/Show', [
            'adjustment' => [
                'id' => $adjustment->id,
                'adjustment_number' => $adjustment->adjustment_number,
                'reason' => ['value' => $adjustment->reason->value, 'label' => $adjustment->reason->label()],
                'status' => $adjustment->status,
                'branch' => $adjustment->branch->name,
                'notes' => $adjustment->notes,
                'decision_note' => $adjustment->decision_note,
                'requested_by' => $adjustment->requester->name,
                'decided_by' => $adjustment->approver?->name,
                'decided_at' => $adjustment->approved_at?->toIso8601String(),
                'created_at' => $adjustment->created_at->toIso8601String(),
                'items' => $adjustment->items->map(fn (InventoryAdjustmentItem $i) => [
                    'id' => $i->id,
                    'sku' => $i->product->sku,
                    'name' => $i->product->name,
                    'quantity_change' => $i->quantity_change,
                    'unit_cost' => $user->can('products.view-cost') && ! $pending ? $i->unit_cost : null,
                ])->values(),
            ],
            'can' => [
                'decide' => $pending && $user->can('inventory.adjust-approve'),
                'ownRequest' => $adjustment->requested_by === $user->id && ! $user->can('branches.access-all'),
                'cost' => $user->can('products.view-cost'),
            ],
        ]);
    }

    public function approve(Request $request, InventoryAdjustment $adjustment): RedirectResponse
    {
        $this->adjustments->approve($request->user(), $adjustment);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Adjustment approved and stock updated.')]);

        return back();
    }

    public function reject(Request $request, InventoryAdjustment $adjustment): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $this->adjustments->reject($request->user(), $adjustment, $data['note']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Adjustment rejected.')]);

        return back();
    }

    /** @return list<AdjustmentReason> reasons this user may record */
    private function creatableReasons(Request $request): array
    {
        return array_values(array_filter(AdjustmentReason::cases(), fn (AdjustmentReason $r) => $request->user()->can($r->permission())));
    }

    /** @return list<array{value: string, label: string}> */
    private function reasonOptions(Request $request): array
    {
        return array_map(fn (AdjustmentReason $r) => ['value' => $r->value, 'label' => $r->label()], AdjustmentReason::cases());
    }
}
