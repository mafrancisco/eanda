<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\MovingAverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders: draft, waiting for approval (above the purchasing threshold), ordered, partly
 * received, received, or cancelled. Goods arrive through StockReceivingService::receiveOrder.
 * Payments to the supplier are recorded here and never edited.
 */
class PurchaseOrderService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly StockNotifier $notifier,
    ) {}

    /**
     * @param  array{supplier_id: int, expected_at?: string|null, notes?: string|null}  $header
     * @param  list<array{product_id: int, quantity: int, unit_cost: string}>  $items
     */
    public function create(User $actor, Branch $branch, array $header, array $items): PurchaseOrder
    {
        $this->authorizeBranch($actor, $branch->id, 'purchase-orders.create');

        return DB::transaction(function () use ($actor, $branch, $header, $items): PurchaseOrder {
            $order = new PurchaseOrder;
            $order->forceFill([
                'organization_id' => $branch->organization_id,
                'branch_id' => $branch->id,
                'po_number' => $this->numbers->next(DocumentType::PurchaseOrder, $branch),
                'status' => PurchaseOrder::DRAFT,
                'payment_status' => 'unpaid',
                'created_by' => $actor->id,
            ]);
            $this->fill($order, $header);
            $order->save();
            $this->replaceItems($order, $items);

            $this->audit->record('purchase_order.created', $order, [], ['po_number' => $order->po_number, 'grand_total' => $order->grand_total, 'lines' => count($items)], branchId: $branch->id, actor: $actor);

            return $order;
        });
    }

    /**
     * @param  array{supplier_id: int, expected_at?: string|null, notes?: string|null}  $header
     * @param  list<array{product_id: int, quantity: int, unit_cost: string}>  $items
     */
    public function update(User $actor, PurchaseOrder $order, array $header, array $items): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $header, $items): PurchaseOrder {
            $locked = $this->lock($order, [PurchaseOrder::DRAFT]);
            $this->authorizeBranch($actor, $locked->branch_id, 'purchase-orders.create');

            $before = $locked->only(['supplier_id', 'grand_total']);
            $this->fill($locked, $header);
            $locked->save();
            $this->replaceItems($locked, $items);

            $this->audit->record('purchase_order.updated', $locked, $before, $locked->only(['supplier_id', 'grand_total']), branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    /** Places the order, or asks for approval when the total is above the threshold. */
    public function submit(User $actor, PurchaseOrder $order): PurchaseOrder
    {
        $submitted = DB::transaction(function () use ($actor, $order): PurchaseOrder {
            $locked = $this->lock($order, [PurchaseOrder::DRAFT]);
            $this->authorizeBranch($actor, $locked->branch_id, 'purchase-orders.create');

            if (! $locked->items()->exists()) {
                throw ValidationException::withMessages(['order' => __('Add at least one product first.')]);
            }
            $supplier = Supplier::query()->find($locked->supplier_id);
            if ($supplier === null || ! $supplier->is_active) {
                throw ValidationException::withMessages(['order' => __('Choose an active supplier before ordering.')]);
            }

            // The supplier's details are frozen at the moment of ordering.
            $locked->forceFill(['supplier_snapshot' => $this->snapshot($supplier)]);

            $threshold = (string) $this->settings->get($locked->organization_id, 'purchasing.approval_threshold', '0.00');
            $needsApproval = bccomp(MovingAverage::num((string) $locked->grand_total), MovingAverage::num($threshold), 2) > 0;
            // An owner who could approve it anyway does not wait for themselves.
            $selfApproves = $needsApproval && $actor->can('purchase-orders.approve') && $actor->can('branches.access-all');

            if ($needsApproval && ! $selfApproves) {
                $locked->forceFill(['status' => PurchaseOrder::PENDING_APPROVAL, 'decision_note' => null])->save();
                $this->audit->record('purchase_order.submitted', $locked, ['status' => PurchaseOrder::DRAFT], ['status' => PurchaseOrder::PENDING_APPROVAL], branchId: $locked->branch_id, actor: $actor);
            } else {
                $this->markOrdered($locked, $actor, $selfApproves ? $actor : null, PurchaseOrder::DRAFT);
            }

            return $locked;
        });

        if ($submitted->status === PurchaseOrder::PENDING_APPROVAL) {
            $this->notifier->purchaseOrderPending($submitted, $actor);
        }

        return $submitted;
    }

    public function approve(User $actor, PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order): PurchaseOrder {
            $locked = $this->lock($order, [PurchaseOrder::PENDING_APPROVAL]);
            $this->authorizeBranch($actor, $locked->branch_id, 'purchase-orders.approve');

            if ($locked->created_by === $actor->id && ! $actor->can('branches.access-all')) {
                throw ValidationException::withMessages(['order' => __('Another manager must approve an order you created.')]);
            }

            $this->markOrdered($locked, $actor, $actor, PurchaseOrder::PENDING_APPROVAL);

            return $locked;
        });
    }

    /** Sends an order back to draft so it can be changed. */
    public function reject(User $actor, PurchaseOrder $order, string $note): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $note): PurchaseOrder {
            $locked = $this->lock($order, [PurchaseOrder::PENDING_APPROVAL]);
            $this->authorizeBranch($actor, $locked->branch_id, 'purchase-orders.approve');

            $locked->forceFill(['status' => PurchaseOrder::DRAFT, 'decision_note' => $note])->save();
            $this->audit->record('purchase_order.rejected', $locked, ['status' => PurchaseOrder::PENDING_APPROVAL], ['status' => PurchaseOrder::DRAFT], $note, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    /** Only before anything has been received or paid. */
    public function cancel(User $actor, PurchaseOrder $order, ?string $note): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $note): PurchaseOrder {
            $locked = $this->lock($order, [PurchaseOrder::DRAFT, PurchaseOrder::PENDING_APPROVAL, PurchaseOrder::ORDERED]);
            // Once placed, cancelling an order is a decision for someone who could approve one.
            $this->authorizeBranch($actor, $locked->branch_id, $locked->status === PurchaseOrder::ORDERED ? 'purchase-orders.approve' : 'purchase-orders.create');

            if ($locked->items()->where('quantity_received', '>', 0)->exists() || bccomp(MovingAverage::num((string) $locked->amount_paid), '0', 2) > 0) {
                throw ValidationException::withMessages(['order' => __('Goods or payments are already recorded against this order, so it cannot be cancelled.')]);
            }

            $before = $locked->status;
            $locked->forceFill(['status' => PurchaseOrder::CANCELLED, 'decision_note' => $note])->save();
            $this->audit->record('purchase_order.cancelled', $locked, ['status' => $before], ['status' => PurchaseOrder::CANCELLED], $note, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    /** The supplier will not deliver the rest. What arrived stays; the order is marked complete. */
    public function close(User $actor, PurchaseOrder $order, string $note): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $note): PurchaseOrder {
            $locked = $this->lock($order, [PurchaseOrder::PARTIALLY_RECEIVED]);
            $this->authorizeBranch($actor, $locked->branch_id, 'purchase-orders.approve');

            $locked->forceFill(['status' => PurchaseOrder::RECEIVED, 'decision_note' => $note])->save();
            $this->audit->record('purchase_order.closed_short', $locked, ['status' => PurchaseOrder::PARTIALLY_RECEIVED], ['status' => PurchaseOrder::RECEIVED], $note, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    /** @param  array{amount: string, method: string, reference_no?: string|null, paid_at?: string|null, notes?: string|null}  $data */
    public function recordPayment(User $actor, PurchaseOrder $order, array $data): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $order, $data): SupplierPayment {
            $locked = $this->lock($order, PurchaseOrder::PAYABLE);
            $this->authorizeBranch($actor, $locked->branch_id, 'supplier-payments.record');

            $amount = MovingAverage::num($data['amount']);
            $balance = bcsub(MovingAverage::num((string) $locked->grand_total), MovingAverage::num((string) $locked->amount_paid), 2);

            if (bccomp($amount, '0', 2) <= 0) {
                throw ValidationException::withMessages(['amount' => __('Enter an amount above zero.')]);
            }
            if (bccomp($amount, $balance, 2) > 0) {
                throw ValidationException::withMessages(['amount' => __('That is more than the :balance still owed.', ['balance' => $balance])]);
            }

            $payment = new SupplierPayment;
            $payment->forceFill([
                'organization_id' => $locked->organization_id,
                'branch_id' => $locked->branch_id,
                'supplier_id' => $locked->supplier_id,
                'purchase_order_id' => $locked->id,
                'method' => $data['method'],
                'amount' => bcadd($amount, '0', 2),
                'paid_at' => $data['paid_at'] ?? now(),
                'reference_no' => $data['reference_no'] ?? null,
                'paid_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ])->save();

            $paid = bcadd(MovingAverage::num((string) $locked->amount_paid), $amount, 2);
            $status = bccomp($paid, MovingAverage::num((string) $locked->grand_total), 2) >= 0 ? 'paid' : 'partial';
            $locked->forceFill(['amount_paid' => $paid, 'payment_status' => $status])->save();

            $this->audit->record('purchase_order.payment_recorded', $locked, [], [
                'amount' => $payment->amount, 'method' => $payment->method, 'reference_no' => $payment->reference_no, 'payment_status' => $status,
            ], branchId: $locked->branch_id, actor: $actor);

            return $payment;
        });
    }

    /** @param  array{supplier_id: int, expected_at?: string|null, notes?: string|null}  $header */
    private function fill(PurchaseOrder $order, array $header): void
    {
        $supplier = Supplier::query()->findOrFail($header['supplier_id']);

        $order->forceFill([
            'supplier_id' => $supplier->id,
            'expected_at' => $header['expected_at'] ?? null,
            'notes' => $header['notes'] ?? null,
            'supplier_snapshot' => $this->snapshot($supplier),
        ]);
    }

    /** @param  list<array{product_id: int, quantity: int, unit_cost: string}>  $items */
    private function replaceItems(PurchaseOrder $order, array $items): void
    {
        $order->items()->delete();

        $subtotal = '0';
        foreach (collect($items)->sortBy('product_id') as $line) {
            $cost = bcadd(MovingAverage::num($line['unit_cost']), '0', 2);
            $total = MovingAverage::round(bcmul(MovingAverage::num($line['quantity']), $cost, 4), 2);

            (new PurchaseOrderItem)->forceFill([
                'purchase_order_id' => $order->id,
                'product_id' => $line['product_id'],
                'quantity_ordered' => $line['quantity'],
                'unit_cost' => $cost,
                'line_total' => $total,
            ])->save();

            $subtotal = bcadd($subtotal, MovingAverage::num($total), 2);
        }

        // Purchase tax is not tracked until taxes arrive with the POS (Phase 4b).
        $order->forceFill(['subtotal' => $subtotal, 'tax_total' => '0.00', 'grand_total' => $subtotal])->save();
    }

    private function markOrdered(PurchaseOrder $order, User $actor, ?User $approver, string $from): void
    {
        $order->forceFill([
            'status' => PurchaseOrder::ORDERED,
            'ordered_at' => now(),
            'approved_by' => $approver?->id,
            'approved_at' => $approver !== null ? now() : null,
            'decision_note' => null,
        ])->save();

        $this->audit->record('purchase_order.ordered', $order, ['status' => $from], ['status' => PurchaseOrder::ORDERED, 'approved_by' => $approver?->id], branchId: $order->branch_id, actor: $actor);
    }

    /** @return array<string, mixed> */
    private function snapshot(Supplier $supplier): array
    {
        return $supplier->only(['code', 'name', 'contact_person', 'phone', 'email', 'address', 'payment_terms']);
    }

    /** @param  list<string>  $expected */
    private function lock(PurchaseOrder $order, array $expected): PurchaseOrder
    {
        /** @var PurchaseOrder $locked */
        $locked = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

        if (! in_array($locked->status, $expected, true)) {
            throw ValidationException::withMessages(['order' => __('This order has already moved on. Reload the page.')]);
        }

        return $locked;
    }

    private function authorizeBranch(User $actor, int $branchId, string $permission): void
    {
        abort_unless($actor->can($permission) && $actor->canAccessBranch($branchId), 403);
    }
}
