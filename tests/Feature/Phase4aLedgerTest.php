<?php

/**
 * Phase 4a review (task 4a.12). Runs every way stock can move through the real screens and
 * services, then checks the one rule the whole phase rests on: the stock table equals the ledger.
 */

use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\InventoryTransfer;
use App\Models\Organization;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\RepairJob;
use App\Models\RepairPart;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\SettingsService;
use App\Services\StockTransferService;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->screen = Product::factory()->create(['organization_id' => $this->org, 'name' => 'Galaxy screen', 'sku' => 'SCR-1', 'selling_price' => '250.00']);
    $this->cable = Product::factory()->create(['organization_id' => $this->org, 'name' => 'USB cable', 'sku' => 'CAB-1']);
    $this->supplier = Supplier::factory()->create(['organization_id' => $this->org, 'is_active' => true]);
    app(SettingsService::class)->update($this->s->organization, 'purchasing', ['approval_threshold' => '100000.00']);
});

/** Every stock row must equal the sum of its ledger lines, and every ledger line must name a real document. */
function expectLedgerToMatchStock(): void
{
    $ledger = InventoryMovement::withoutGlobalScopes()->get();
    expect($ledger)->not->toBeEmpty();

    foreach (InventoryStock::withoutGlobalScopes()->get() as $stock) {
        $lines = $ledger->where('branch_id', $stock->branch_id)->where('product_id', $stock->product_id);
        expect($stock->quantity_on_hand)->toBe((int) $lines->sum('quantity'))
            ->and($stock->quantity_on_hand)->toBe($lines->sortBy('id')->last()->balance_after);
    }

    foreach ($ledger as $line) {
        $reference = $line->reference_type::query()->withoutGlobalScopes()->find($line->reference_id);
        expect($reference)->not->toBeNull("Ledger line {$line->id} points at a missing {$line->reference_type} {$line->reference_id}");
    }

    test()->artisan('inventory:reconcile')->assertSuccessful();
}

it('keeps stock equal to the ledger across receiving, orders, repairs, transfers and adjustments', function () {
    $a = $this->s->a;
    $b = $this->s->b;

    // Direct receipt.
    $this->actingAs($this->s->managerA)->post(route('inventory.receiving.store'), [
        'branch_id' => $a->id, 'reason' => 'Opening stock',
        'items' => [['product_id' => $this->screen->id, 'quantity' => 10, 'unit_cost' => '100.00'], ['product_id' => $this->cable->id, 'quantity' => 20, 'unit_cost' => '5.00']],
    ])->assertSessionHasNoErrors();

    // Purchase order, received in two deliveries at a different price.
    $this->actingAs($this->s->managerA)->post(route('purchasing.orders.store'), [
        'branch_id' => $a->id, 'supplier_id' => $this->supplier->id,
        'items' => [['product_id' => $this->screen->id, 'quantity' => 6, 'unit_cost' => '130.00']],
    ])->assertSessionHasNoErrors();
    $order = PurchaseOrder::query()->latest('id')->firstOrFail();
    $this->post(route('purchasing.orders.submit', $order))->assertSessionHasNoErrors();
    $line = $order->items()->firstOrFail();
    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.receive', $order), ['lines' => [$line->id => ['quantity' => 4]]])->assertSessionHasNoErrors();
    $this->post(route('purchasing.orders.receive', $order), ['lines' => [$line->id => ['quantity' => 2, 'unit_cost' => '140.00']]])->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe(PurchaseOrder::RECEIVED);

    // Repair: use three screens and hand them all back, then use two cables.
    $job = RepairJob::factory()->create(['branch_id' => $a->id, 'received_by' => $this->s->cashierA->id, 'technician_id' => $this->s->technicianA->id, 'status_code' => 'in_progress']);
    $this->actingAs($this->s->technicianA)->post(route('repairs.parts.store', $job), ['product_id' => $this->screen->id, 'quantity' => 3])->assertSessionHasNoErrors();
    $this->post(route('repairs.parts.return', [$job, RepairPart::query()->latest('id')->firstOrFail()]), ['reason' => 'Unused'])->assertSessionHasNoErrors();
    $this->post(route('repairs.parts.store', $job), ['product_id' => $this->cable->id, 'quantity' => 2])->assertSessionHasNoErrors();

    // Transfer to branch B, received in full.
    $transfers = app(StockTransferService::class);
    $transfers->request($this->s->managerB, $a, $b, [['product_id' => $this->screen->id, 'quantity' => 5]], null);
    $transfer = InventoryTransfer::withoutGlobalScopes()->firstOrFail();
    $transfers->approve($this->s->managerA, $transfer);
    $transfers->release($this->s->inventoryA, $transfer);
    $transfers->receive($this->s->managerB, $transfer);

    // Adjustments: one posted at once, one found stock.
    $this->actingAs($this->s->inventoryA)->post(route('inventory.adjustments.store'), [
        'branch_id' => $a->id, 'reason' => 'damaged', 'notes' => 'Dropped', 'items' => [['product_id' => $this->cable->id, 'quantity' => 3]],
    ])->assertSessionHasNoErrors();

    // 16 screens arrived, the 3 used came back, and 5 went to branch B.
    $onHand = fn (Branch $branch, Product $p) => (int) InventoryStock::withoutGlobalScopes()->where('branch_id', $branch->id)->where('product_id', $p->id)->value('quantity_on_hand');
    expect($onHand($a, $this->screen))->toBe(16 - 5)
        ->and($onHand($b, $this->screen))->toBe(5)
        ->and($onHand($a, $this->cable))->toBe(20 - 2 - 3);

    $types = InventoryMovement::withoutGlobalScopes()->pluck('movement_type')->map(fn ($t) => $t->value)->unique()->sort()->values()->all();
    expect($types)->toContain('purchase_receipt', 'repair_consumption', 'repair_reversal', 'transfer_out', 'transfer_in');

    expectLedgerToMatchStock();
});

it('never lets any flow take stock below zero, and leaves nothing behind when it refuses', function () {
    $a = $this->s->a;
    app(InventoryService::class)->move($this->s->managerA, $a, $this->screen, MovementType::PurchaseReceipt, 3, $a, '100.00');
    $before = InventoryMovement::withoutGlobalScopes()->count();

    // Repair part, a damaged-stock write-off and a transfer all ask for more than the three on the shelf.
    $job = RepairJob::factory()->create(['branch_id' => $a->id, 'received_by' => $this->s->cashierA->id, 'technician_id' => $this->s->technicianA->id, 'status_code' => 'in_progress']);
    $this->actingAs($this->s->technicianA)->post(route('repairs.parts.store', $job), ['product_id' => $this->screen->id, 'quantity' => 4])->assertSessionHasErrors('quantity');
    $this->actingAs($this->s->inventoryA)->post(route('inventory.adjustments.store'), [
        'branch_id' => $a->id, 'reason' => 'damaged', 'notes' => 'x', 'items' => [['product_id' => $this->screen->id, 'quantity' => 4]],
    ])->assertSessionHasErrors('items');

    $transfers = app(StockTransferService::class);
    $transfers->request($this->s->managerB, $a, $this->s->b, [['product_id' => $this->screen->id, 'quantity' => 4]], null);
    $transfer = InventoryTransfer::withoutGlobalScopes()->firstOrFail();
    $transfers->approve($this->s->managerA, $transfer);
    expect(fn () => $transfers->release($this->s->inventoryA, $transfer))->toThrow(ValidationException::class);

    expect(InventoryStock::withoutGlobalScopes()->where('branch_id', $a->id)->value('quantity_on_hand'))->toBe(3)
        ->and(InventoryMovement::withoutGlobalScopes()->count())->toBe($before)
        ->and(RepairPart::query()->count())->toBe(0);

    expectLedgerToMatchStock();
});

it('keeps another organization out of every purchasing and repair part endpoint', function () {
    $other = Organization::factory()->create();
    $foreignBranch = Branch::factory()->for($other)->create();
    $foreignSupplier = Supplier::factory()->create(['organization_id' => $other->id, 'is_active' => true]);
    $foreignProduct = Product::factory()->create(['organization_id' => $other->id]);
    $foreignJob = RepairJob::factory()->create(['branch_id' => $foreignBranch->id]);

    // Orders cannot use another organization's supplier, product or branch.
    $payload = ['branch_id' => $this->s->a->id, 'supplier_id' => $this->supplier->id, 'items' => [['product_id' => $this->screen->id, 'quantity' => 1, 'unit_cost' => '1.00']]];
    $this->actingAs($this->s->owner);
    $this->post(route('purchasing.orders.store'), [...$payload, 'supplier_id' => $foreignSupplier->id])->assertSessionHasErrors('supplier_id');
    $this->post(route('purchasing.orders.store'), [...$payload, 'items' => [['product_id' => $foreignProduct->id, 'quantity' => 1, 'unit_cost' => '1.00']]])->assertSessionHasErrors('items.0.product_id');
    $this->post(route('purchasing.orders.store'), [...$payload, 'branch_id' => $foreignBranch->id])->assertSessionHasErrors('branch_id');
    expect(PurchaseOrder::withoutGlobalScopes()->count())->toBe(0);

    // Their orders, jobs and parts do not exist for us.
    $this->post(route('purchasing.orders.store'), $payload)->assertSessionHasNoErrors();
    $mine = PurchaseOrder::query()->firstOrFail();
    $theirs = (function () use ($other, $foreignBranch, $foreignSupplier) {
        $order = new PurchaseOrder;
        $order->forceFill([
            'organization_id' => $other->id, 'branch_id' => $foreignBranch->id, 'po_number' => 'X-PO-1', 'supplier_id' => $foreignSupplier->id,
            'status' => PurchaseOrder::ORDERED, 'payment_status' => 'unpaid', 'created_by' => User::factory()->create(['organization_id' => $other->id])->id,
            'subtotal' => '10.00', 'tax_total' => '0.00', 'grand_total' => '10.00',
        ])->save();

        return $order;
    })();
    foreach (['show' => 'get', 'edit' => 'get', 'submit' => 'post', 'approve' => 'post', 'cancel' => 'post', 'receive' => 'post', 'pay' => 'post', 'close' => 'post'] as $name => $method) {
        $this->{$method}(route("purchasing.orders.{$name}", $theirs))->assertNotFound();
    }
    $this->post(route('repairs.parts.store', $foreignJob), ['product_id' => $this->screen->id, 'quantity' => 1])->assertNotFound();
    expect($mine->fresh()->organization_id)->toBe($this->org);
});
