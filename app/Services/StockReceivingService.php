<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Support\MovingAverage;
use Illuminate\Support\Facades\DB;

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
     * @param  array<string, mixed>  $data  validated input: reason, supplier_id, supplier_invoice_no, notes and items (product_id, quantity, unit_cost)
     */
    public function receive(User $actor, Branch $branch, array $data): PurchaseReceipt
    {
        abort_unless($actor->can('inventory.receive'), 403);

        return DB::transaction(function () use ($actor, $branch, $data): PurchaseReceipt {
            $receipt = new PurchaseReceipt([
                'branch_id' => $branch->id,
                'receipt_number' => $this->numbers->next(DocumentType::Receiving, $branch),
                'supplier_id' => $data['supplier_id'] ?? null,
                'received_by' => $actor->id,
                'received_at' => now(),
                'supplier_invoice_no' => $data['supplier_invoice_no'] ?? null,
                'reason' => $data['reason'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            $receipt->forceFill(['organization_id' => $branch->organization_id])->save();

            // Ascending product id, so parallel receipts lock stock rows in the same order.
            /** @var list<array{product_id: int, quantity: int, unit_cost: string}> $items */
            $items = $data['items'];
            $lines = collect($items)->sortBy('product_id')->values();
            $products = Product::query()->whereIn('id', $lines->pluck('product_id'))->get()->keyBy('id');

            $units = 0;
            $value = '0';
            foreach ($lines as $line) {
                $product = $products->get($line['product_id']) ?? abort(422);
                $cost = MovingAverage::round(MovingAverage::num($line['unit_cost']), MovingAverage::COST_SCALE);

                PurchaseReceiptItem::query()->create([
                    'purchase_receipt_id' => $receipt->id,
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
                'lines' => $lines->count(),
                'units' => $units,
                'value' => MovingAverage::round($value, 2),
                'reason' => $receipt->reason,
            ], branchId: $branch->id, actor: $actor);

            return $receipt;
        });
    }
}
