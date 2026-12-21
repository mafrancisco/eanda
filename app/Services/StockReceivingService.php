<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Support\MovingAverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Posts goods into a branch. The receipt is the document behind each ledger line, and it can
 * never be edited afterwards. A mistake is corrected with an adjustment.
 */
class StockReceivingService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly DocumentNumberService $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Direct receipt, without a purchase order. It must give a reason.
     *
     * @param  array<string, mixed>  $data  validated input: reason, supplier_id, supplier_invoice_no, notes and items (product_id, quantity, unit_cost)
     */
    public function receive(User $actor, Branch $branch, array $data): PurchaseReceipt
    {
        abort_unless($actor->can('inventory.receive'), 403);

        /** @var list<array{product_id: int, quantity: int, unit_cost: string}> $items */
        $items = $data['items'];

        return DB::transaction(fn (): PurchaseReceipt => $this->post($actor, $branch, [
            'supplier_id' => $data['supplier_id'] ?? null,
            'supplier_invoice_no' => $data['supplier_invoice_no'] ?? null,
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
        ], $items));
    }

    /**
     * Goods arriving against a purchase order. Each line may not exceed what is still outstanding.
     *
     * @param  array<int|string, array{quantity?: int|string|null, unit_cost?: string|null}>  $lines  order item id => what arrived
     */
    public function receiveOrder(User $actor, PurchaseOrder $order, array $lines, ?string $invoiceNo, ?string $notes): PurchaseReceipt
    {
        abort_unless($actor->can('purchase-orders.receive') && $actor->canAccessBranch($order->branch_id), 403);

        return DB::transaction(function () use ($actor, $order, $lines, $invoiceNo, $notes): PurchaseReceipt {
            // Locking the order stops two people receiving the same delivery twice.
            /** @var PurchaseOrder $locked */
            $locked = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, PurchaseOrder::RECEIVABLE, true)) {
                throw ValidationException::withMessages(['order' => __('Goods can only be received against an order that has been placed and is not complete.')]);
            }

            $orderItems = $locked->items()->get()->keyBy('id');
            $errors = [];
            $receiving = [];
            foreach ($lines as $itemId => $line) {
                $item = $orderItems->get((int) $itemId) ?? throw ValidationException::withMessages(['lines' => __('A line does not belong to this order.')]);
                $quantity = isset($line['quantity']) && $line['quantity'] !== '' ? (int) $line['quantity'] : 0;
                if ($quantity === 0) {
                    continue;
                }
                if ($quantity < 0 || $quantity > $item->remaining()) {
                    $errors["lines.{$item->id}.quantity"] = __('Only :n still to receive.', ['n' => $item->remaining()]);

                    continue;
                }
                $receiving[] = ['item' => $item, 'quantity' => $quantity, 'unit_cost' => (string) (($line['unit_cost'] ?? null) ?: $item->unit_cost)];
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            if ($receiving === []) {
                throw ValidationException::withMessages(['lines' => __('Enter what arrived for at least one line.')]);
            }

            $branch = Branch::query()->withoutGlobalScopes()->findOrFail($locked->branch_id);
            $receipt = $this->post($actor, $branch, [
                'purchase_order_id' => $locked->id,
                'supplier_id' => $locked->supplier_id,
                'supplier_invoice_no' => $invoiceNo,
                'reason' => null,
                'notes' => $notes,
            ], array_map(fn (array $r) => [
                'product_id' => $r['item']->product_id,
                'quantity' => $r['quantity'],
                'unit_cost' => $r['unit_cost'],
                'purchase_order_item_id' => $r['item']->id,
            ], $receiving));

            foreach ($receiving as $r) {
                $r['item']->forceFill(['quantity_received' => $r['item']->quantity_received + $r['quantity']])->save();
            }

            $complete = $locked->items()->whereColumn('quantity_received', '<', 'quantity_ordered')->doesntExist();
            $before = $locked->status;
            $locked->forceFill(['status' => $complete ? PurchaseOrder::RECEIVED : PurchaseOrder::PARTIALLY_RECEIVED])->save();
            $this->audit->record('purchase_order.received', $locked, ['status' => $before], ['status' => $locked->status, 'receipt_number' => $receipt->receipt_number], branchId: $branch->id, actor: $actor);

            return $receipt;
        });
    }

    /**
     * Writes the receipt, its lines and the stock movements. Runs inside the caller's transaction.
     *
     * @param  array<string, mixed>  $header
     * @param  list<array{product_id: int, quantity: int, unit_cost: string, purchase_order_item_id?: int}>  $items
     */
    private function post(User $actor, Branch $branch, array $header, array $items): PurchaseReceipt
    {
        $receipt = new PurchaseReceipt([
            'branch_id' => $branch->id,
            'receipt_number' => $this->numbers->next(DocumentType::Receiving, $branch),
            'purchase_order_id' => $header['purchase_order_id'] ?? null,
            'supplier_id' => $header['supplier_id'],
            'received_by' => $actor->id,
            'received_at' => now(),
            'supplier_invoice_no' => $header['supplier_invoice_no'],
            'reason' => $header['reason'],
            'notes' => $header['notes'],
        ]);
        $receipt->forceFill(['organization_id' => $branch->organization_id])->save();

        // Ascending product id, so parallel receipts lock stock rows in the same order.
        $lines = collect($items)->sortBy('product_id')->values();
        $products = Product::query()->whereIn('id', $lines->pluck('product_id'))->get()->keyBy('id');

        $units = 0;
        $value = '0';
        foreach ($lines as $line) {
            $product = $products->get($line['product_id']) ?? abort(422);
            $cost = MovingAverage::round(MovingAverage::num($line['unit_cost']), MovingAverage::COST_SCALE);

            PurchaseReceiptItem::query()->create([
                'purchase_receipt_id' => $receipt->id,
                'purchase_order_item_id' => $line['purchase_order_item_id'] ?? null,
                'product_id' => $product->id,
                'quantity' => $line['quantity'],
                'unit_cost' => $cost,
            ]);

            // The supplier's catalog remembers the latest price paid for each product.
            if ($receipt->supplier_id !== null) {
                SupplierProduct::query()->updateOrCreate(
                    ['supplier_id' => $receipt->supplier_id, 'product_id' => $product->id],
                    ['last_cost' => MovingAverage::round(MovingAverage::num($cost), 2)],
                );
            }

            $this->inventory->move($actor, $branch, $product, MovementType::PurchaseReceipt, (int) $line['quantity'], $receipt, $cost, "Receipt {$receipt->receipt_number}");

            $units += (int) $line['quantity'];
            $value = bcadd($value, bcmul(MovingAverage::num($line['quantity']), MovingAverage::num($cost), 6), 6);
        }

        $this->audit->record('inventory.received', $receipt, [], [
            'receipt_number' => $receipt->receipt_number,
            'purchase_order_id' => $receipt->purchase_order_id,
            'lines' => $lines->count(),
            'units' => $units,
            'value' => MovingAverage::round($value, 2),
            'reason' => $receipt->reason,
        ], branchId: $branch->id, actor: $actor);

        return $receipt;
    }
}
