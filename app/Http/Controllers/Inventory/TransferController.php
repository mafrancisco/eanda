<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\TransferRequest;
use App\Models\Branch;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferItem;
use App\Models\User;
use App\Services\BranchContext;
use App\Services\StockTransferService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stock transfers between branches. Reading needs inventory.history. Each action has its own
 * permission and branch check in the routes and in StockTransferService.
 */
class TransferController extends Controller
{
    public function __construct(private readonly BranchContext $context, private readonly StockTransferService $transfers) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:requested,approved,rejected,cancelled,in_transit,received'],
            'direction' => ['nullable', 'in:outgoing,incoming'],
        ]);
        $user = $request->user();
        $branchId = $this->context->currentId($user);

        $rows = InventoryTransfer::query()->visibleTo($user)
            ->with(['fromBranch:id,code,name', 'toBranch:id,code,name', 'requester:id,name'])
            ->withCount('items')
            ->when($branchId, fn (Builder $q, int $id) => $q->where(fn (Builder $q) => $q->where('from_branch_id', $id)->orWhere('to_branch_id', $id)))
            ->when($branchId && ($filters['direction'] ?? null) === 'outgoing', fn (Builder $q) => $q->where('from_branch_id', $branchId))
            ->when($branchId && ($filters['direction'] ?? null) === 'incoming', fn (Builder $q) => $q->where('to_branch_id', $branchId))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where('transfer_number', 'like', "%{$s}%"))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            // What is still moving comes first.
            ->orderByRaw("status IN ('requested', 'approved', 'in_transit') DESC")->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (InventoryTransfer $t) => [
                'id' => $t->id,
                'transfer_number' => $t->transfer_number,
                'status' => $t->status,
                'from' => $t->fromBranch->name,
                'to' => $t->toBranch->name,
                'lines' => $t->items_count,
                'discrepancy' => $t->has_discrepancy && $t->discrepancy_resolved_at === null,
                'by' => $t->requester->name,
                'at' => $t->requested_at->toIso8601String(),
            ]);

        return Inertia::render('inventory/transfers/Index', [
            'transfers' => $rows,
            'filters' => $filters,
            'canFilterDirection' => $branchId !== null,
            'can' => ['request' => $user->can('transfers.request')],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();
        $current = $this->context->currentId($user);

        return Inertia::render('inventory/transfers/Create', [
            // Every active branch can be the other side of a transfer. Only the user's own have stock figures.
            'branches' => Branch::query()->withoutGlobalScopes()->where('organization_id', $user->organization_id)->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn (Branch $b) => ['value' => $b->id, 'label' => "{$b->name} ({$b->code})", 'mine' => $user->canAccessBranch($b)])->values(),
            'currentBranchId' => $current,
        ]);
    }

    public function store(TransferRequest $request): RedirectResponse
    {
        $transfer = $this->transfers->request($request->user(), $request->from(), $request->to(), $request->validated('items'), $request->validated('notes'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transfer requested.')]);

        return to_route('inventory.transfers.show', $transfer);
    }

    public function show(Request $request, InventoryTransfer $transfer): Response
    {
        $transfer->load(['fromBranch:id,code,name', 'toBranch:id,code,name', 'requester:id,name', 'approver:id,name', 'releaser:id,name', 'receiver:id,name', 'resolver:id,name', 'items.product:id,sku,name']);
        $user = $request->user();
        $cost = $user->can('products.view-cost');
        $fromMine = $user->canAccessBranch($transfer->from_branch_id);
        $own = $transfer->requested_by === $user->id && ! $user->can('branches.access-all');

        return Inertia::render('inventory/transfers/Show', [
            'transfer' => [
                'id' => $transfer->id,
                'transfer_number' => $transfer->transfer_number,
                'status' => $transfer->status,
                'from' => $transfer->fromBranch->name,
                'to' => $transfer->toBranch->name,
                'notes' => $transfer->notes,
                'decision_note' => $transfer->decision_note,
                'has_discrepancy' => $transfer->has_discrepancy,
                'resolved_at' => $transfer->discrepancy_resolved_at?->toIso8601String(),
                'resolved_by' => $transfer->resolver?->name,
                'resolution_note' => $transfer->resolution_note,
                'steps' => [
                    ['label' => 'Requested', 'by' => $transfer->requester->name, 'at' => $transfer->requested_at->toIso8601String()],
                    ...($transfer->approved_at ? [['label' => $transfer->status === InventoryTransfer::REJECTED ? 'Rejected' : 'Approved', 'by' => $transfer->approver?->name, 'at' => $transfer->approved_at->toIso8601String()]] : []),
                    ...($transfer->released_at ? [['label' => 'Sent', 'by' => $transfer->releaser?->name, 'at' => $transfer->released_at->toIso8601String()]] : []),
                    ...($transfer->received_at ? [['label' => 'Received', 'by' => $transfer->receiver?->name, 'at' => $transfer->received_at->toIso8601String()]] : []),
                ],
                'items' => $transfer->items->map(fn (InventoryTransferItem $i) => [
                    'id' => $i->id,
                    'sku' => $i->product->sku,
                    'name' => $i->product->name,
                    'requested' => $i->quantity_requested,
                    'released' => $i->quantity_released,
                    'received' => $i->quantity_received,
                    'shortfall' => $transfer->status === InventoryTransfer::RECEIVED ? $i->shortfall() : 0,
                    'discrepancy_note' => $i->discrepancy_note,
                    'unit_cost' => $cost && $transfer->released_at ? $i->unit_cost : null,
                ])->values(),
            ],
            'can' => [
                'decide' => $transfer->status === InventoryTransfer::REQUESTED && $user->can('transfers.approve') && $fromMine,
                'ownRequest' => $own,
                'cancel' => in_array($transfer->status, [InventoryTransfer::REQUESTED, InventoryTransfer::APPROVED], true)
                    && ($transfer->requested_by === $user->id || ($user->can('transfers.approve') && $fromMine)),
                'release' => $transfer->status === InventoryTransfer::APPROVED && $user->can('transfers.release') && $fromMine,
                'receive' => $transfer->status === InventoryTransfer::IN_TRANSIT && $user->can('transfers.receive') && $user->canAccessBranch($transfer->to_branch_id),
                'resolve' => $transfer->status === InventoryTransfer::RECEIVED && $transfer->has_discrepancy && $transfer->discrepancy_resolved_at === null
                    && $user->can('transfers.approve') && ($fromMine || $user->canAccessBranch($transfer->to_branch_id)),
                'cost' => $cost,
            ],
        ]);
    }

    public function approve(Request $request, InventoryTransfer $transfer): RedirectResponse
    {
        $this->transfers->approve($request->user(), $transfer);

        return $this->done(__('Transfer approved.'));
    }

    public function reject(Request $request, InventoryTransfer $transfer): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $this->transfers->reject($request->user(), $transfer, $data['note']);

        return $this->done(__('Transfer rejected.'));
    }

    public function cancel(Request $request, InventoryTransfer $transfer): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->transfers->cancel($request->user(), $transfer, $data['note'] ?? null);

        return $this->done(__('Transfer cancelled.'));
    }

    public function release(Request $request, InventoryTransfer $transfer): RedirectResponse
    {
        $data = $request->validate([
            'quantities' => ['nullable', 'array'],
            'quantities.*' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);
        $this->transfers->release($request->user(), $transfer, $data['quantities'] ?? []);

        return $this->done(__('Transfer sent. Stock has left :branch.', ['branch' => $transfer->fromBranch()->value('name')]));
    }

    public function receive(Request $request, InventoryTransfer $transfer): RedirectResponse
    {
        $data = $request->validate([
            'received' => ['nullable', 'array'],
            'received.*.quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'received.*.note' => ['nullable', 'string', 'max:500'],
        ]);
        $received = $this->transfers->receive($request->user(), $transfer, $data['received'] ?? []);

        return $this->done($received->has_discrepancy ? __('Transfer received, with a difference to resolve.') : __('Transfer received.'));
    }

    public function resolve(Request $request, InventoryTransfer $transfer): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $this->transfers->resolveDiscrepancy($request->user(), $transfer, $data['note']);

        return $this->done(__('Discrepancy resolved.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
