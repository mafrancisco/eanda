<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\Branch;
use App\Models\InventoryAdjustment;
use App\Models\InventoryTransfer;
use App\Models\PurchaseOrder;
use App\Models\StockCount;
use App\Models\User;
use App\Notifications\StockNotification;
use Illuminate\Support\Collection;

/**
 * In-app notifications for stock documents. Runs after the change is saved and never lets a
 * notification problem break the workflow.
 */
class StockNotifier
{
    public function __construct(private readonly NotificationPreferences $preferences) {}

    public function transferRequested(InventoryTransfer $transfer, User $actor): void
    {
        $this->safely(function () use ($transfer, $actor) {
            $transfer->loadMissing(['fromBranch:id,name', 'toBranch:id,name']);

            $this->send($this->staffWith('transfers.approve', $transfer->from_branch_id), $actor, NotificationType::TransferRequested, $transfer->from_branch_id,
                __('Transfer :number needs approval', ['number' => $transfer->transfer_number]),
                __(':to is asking :from for stock', ['to' => $transfer->toBranch->name, 'from' => $transfer->fromBranch->name]),
                transferId: $transfer->id);
        });
    }

    public function transferDecided(InventoryTransfer $transfer, bool $approved, User $actor): void
    {
        $this->safely(function () use ($transfer, $approved, $actor) {
            $requester = User::query()->where('is_active', true)->find($transfer->requested_by);

            if ($requester) {
                $this->send(collect([$requester]), $actor, NotificationType::TransferDecided, $transfer->from_branch_id,
                    $approved
                        ? __('Transfer :number was approved', ['number' => $transfer->transfer_number])
                        : __('Transfer :number was rejected', ['number' => $transfer->transfer_number]),
                    $approved ? __('Approved by :name', ['name' => $actor->name]) : (string) $transfer->decision_note,
                    transferId: $transfer->id);
            }

            // An approved transfer is now waiting to be packed at the source.
            if ($approved) {
                $this->send($this->staffWith('transfers.release', $transfer->from_branch_id), $actor, NotificationType::TransferDecided, $transfer->from_branch_id,
                    __('Transfer :number is ready to release', ['number' => $transfer->transfer_number]), __('Approved by :name', ['name' => $actor->name]),
                    transferId: $transfer->id);
            }
        });
    }

    public function transferShipped(InventoryTransfer $transfer, User $actor): void
    {
        $this->safely(function () use ($transfer, $actor) {
            $transfer->loadMissing('fromBranch:id,name');

            $this->send($this->staffWith('transfers.receive', $transfer->to_branch_id), $actor, NotificationType::TransferShipped, $transfer->to_branch_id,
                __('Transfer :number is on its way', ['number' => $transfer->transfer_number]),
                __('Sent from :from. Count it when it arrives.', ['from' => $transfer->fromBranch->name]),
                transferId: $transfer->id);
        });
    }

    public function transferReceived(InventoryTransfer $transfer, User $actor): void
    {
        $this->safely(function () use ($transfer, $actor) {
            $short = $transfer->has_discrepancy;
            $title = $short
                ? __('Transfer :number arrived short', ['number' => $transfer->transfer_number])
                : __('Transfer :number was received', ['number' => $transfer->transfer_number]);
            $body = $short ? __('A manager has to resolve the difference.') : __('Received by :name', ['name' => $actor->name]);

            $people = User::query()->where('is_active', true)->whereIn('id', array_filter([$transfer->requested_by, $transfer->released_by]))->get();
            $this->send($people, $actor, NotificationType::TransferReceived, $transfer->from_branch_id, $title, $body, transferId: $transfer->id);

            if ($short) {
                $this->send($this->staffWith('transfers.approve', $transfer->from_branch_id)->reject(fn (User $u) => $people->contains('id', $u->id)), $actor, NotificationType::TransferReceived, $transfer->from_branch_id, $title, $body, transferId: $transfer->id);
            }
        });
    }

    public function adjustmentPending(InventoryAdjustment $adjustment, User $actor): void
    {
        $this->safely(function () use ($adjustment, $actor) {
            $this->send($this->staffWith('inventory.adjust-approve', $adjustment->branch_id), $actor, NotificationType::AdjustmentPending, $adjustment->branch_id,
                __('Adjustment :number needs approval', ['number' => $adjustment->adjustment_number]),
                __(':reason, requested by :name', ['reason' => $adjustment->reason->label(), 'name' => $actor->name]),
                adjustmentId: $adjustment->id);
        });
    }

    public function countSubmitted(StockCount $count, User $actor): void
    {
        $this->safely(function () use ($count, $actor) {
            $this->send($this->staffWith('inventory.count-post', $count->branch_id), $actor, NotificationType::CountSubmitted, $count->branch_id,
                __('Stock count :number is ready for review', ['number' => $count->count_number]),
                __('Submitted by :name', ['name' => $actor->name]),
                countId: $count->id);
        });
    }

    public function purchaseOrderPending(PurchaseOrder $order, User $actor): void
    {
        $this->safely(function () use ($order, $actor) {
            $this->send($this->staffWith('purchase-orders.approve', $order->branch_id), $actor, NotificationType::PurchaseOrderPending, $order->branch_id,
                __('Purchase order :number needs approval', ['number' => $order->po_number]),
                __(':supplier, total :total, from :name', ['supplier' => $order->supplier_snapshot['name'] ?? '', 'total' => $order->grand_total, 'name' => $actor->name]),
                purchaseOrderId: $order->id);
        });
    }

    /**
     * Tells the branch's buyers that products reached their reorder level. Sent by the scheduler, so no one is the actor.
     *
     * @param  list<string>  $listed  the first few products, as "name (on hand)"
     */
    public function lowStock(Branch $branch, int $count, array $listed): void
    {
        $this->safely(function () use ($branch, $count, $listed) {
            $more = $count - count($listed);
            $this->send($this->staffWith('purchase-orders.create', $branch->id), null, NotificationType::LowStock, $branch->id,
                trans_choice(':count product needs reordering at :branch|:count products need reordering at :branch', $count, ['count' => $count, 'branch' => $branch->name]),
                implode(', ', $listed).($more > 0 ? __(' and :n more', ['n' => $more]) : ''),
                lowStock: true);
        });
    }

    /** @return Collection<int, User> Active staff holding the permission who work in the branch. */
    private function staffWith(string $permission, int $branchId): Collection
    {
        return User::query()->where('is_active', true)->permission($permission)->get()
            ->filter(fn (User $u) => $u->canAccessBranch($branchId))->values();
    }

    /** @param  Collection<int, User>  $recipients */
    private function send(Collection $recipients, ?User $actor, NotificationType $type, int $branchId, string $title, string $body, ?int $transferId = null, ?int $adjustmentId = null, ?int $countId = null, ?int $purchaseOrderId = null, bool $lowStock = false): void
    {
        foreach ($recipients as $recipient) {
            if ($recipient->id === $actor?->id || ! $this->preferences->enabled($recipient, $type, $branchId)) {
                continue;
            }

            $recipient->notify(new StockNotification($type, $branchId, $title, $body, $transferId, $adjustmentId, $countId, $purchaseOrderId, $lowStock));
        }
    }

    private function safely(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
