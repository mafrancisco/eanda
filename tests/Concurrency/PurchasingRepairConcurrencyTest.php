<?php

use App\Actions\Repairs\RecordRepairPart;
use App\Enums\MovementType;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\RepairJob;
use App\Models\RepairPart;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\PurchaseOrderService;
use App\Services\StockReceivingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->s = scenario();
    $this->product = Product::factory()->create(['organization_id' => $this->s->organization->id, 'selling_price' => '250.00']);
    $this->onHand = fn () => (int) InventoryStock::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->where('product_id', $this->product->id)->value('quantity_on_hand');
});

it('never uses more repair parts than are on the shelf when technicians race', function () {
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $this->product, MovementType::PurchaseReceipt, 6, $this->s->a, '100.00');
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id, 'technician_id' => $this->s->technicianA->id, 'status_code' => 'in_progress']);

    // 4 processes x 3 attempts = 12 single parts for 6 units.
    $code = sprintf(
        '$j = %1$s::withoutGlobalScopes()->find(%2$d); $u = %3$s::find(%4$d);'
        .'foreach (range(1, 3) as $i) { try { app(%5$s::class)->handle($u, $j, ["product_id" => %6$d, "quantity" => 1]); echo "R:used\n"; }'
        .' catch (%7$s) { echo "R:short\n"; } }',
        RepairJob::class, $job->id, User::class, $this->s->technicianA->id, RecordRepairPart::class, $this->product->id, ValidationException::class,
    );

    $results = array_count_values(runParallel(4, $code));

    expect($results['R:used'])->toBe(6)->and($results['R:short'])->toBe(6)
        ->and(($this->onHand)())->toBe(0)
        ->and(RepairPart::query()->withoutGlobalScopes()->count())->toBe(6)
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'repair_consumption')->count())->toBe(6)
        // The bill holds exactly the parts that were taken: 6 x 250.00.
        ->and($job->fresh()->balance)->toBe('1500.00');

    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('receives each unit of an order only once when several people record the same delivery', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->s->organization->id, 'is_active' => true]);
    $orders = app(PurchaseOrderService::class);
    $order = $orders->create($this->s->managerA, $this->s->a, ['supplier_id' => $supplier->id], [['product_id' => $this->product->id, 'quantity' => 10, 'unit_cost' => '90.00']]);
    // The owner places it, which needs no second approver.
    $orders->submit($this->s->owner, $order);
    $item = $order->items()->firstOrFail();
    expect($order->fresh()->status)->toBe(PurchaseOrder::ORDERED);

    // 5 processes x 2 attempts to book 3 units. Ten units ordered, so three deliveries fit.
    $code = sprintf(
        '$o = %1$s::withoutGlobalScopes()->find(%2$d); $u = %3$s::find(%4$d);'
        .'foreach (range(1, 2) as $i) { try { app(%5$s::class)->receiveOrder($u, $o, [%6$d => ["quantity" => 3]], null, null); echo "R:received\n"; }'
        .' catch (%7$s) { echo "R:refused\n"; } }',
        PurchaseOrder::class, $order->id, User::class, $this->s->inventoryA->id, StockReceivingService::class, $item->id, ValidationException::class,
    );

    $results = array_count_values(runParallel(5, $code));

    expect($results['R:received'])->toBe(3)->and($results['R:refused'])->toBe(7)
        ->and(($this->onHand)())->toBe(9)
        ->and($item->fresh()->quantity_received)->toBe(9)
        ->and($order->fresh()->status)->toBe(PurchaseOrder::PARTIALLY_RECEIVED)
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'purchase_receipt')->count())->toBe(3);

    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('records payments against an order without ever paying more than the total', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->s->organization->id, 'is_active' => true]);
    $orders = app(PurchaseOrderService::class);
    $order = $orders->create($this->s->managerA, $this->s->a, ['supplier_id' => $supplier->id], [['product_id' => $this->product->id, 'quantity' => 10, 'unit_cost' => '100.00']]);
    $orders->submit($this->s->owner, $order);

    // 1,000.00 owed. 4 processes x 2 attempts of 300.00 means three fit and five are refused.
    $code = sprintf(
        '$o = %1$s::withoutGlobalScopes()->find(%2$d); $u = %3$s::find(%4$d);'
        .'foreach (range(1, 2) as $i) { try { app(%5$s::class)->recordPayment($u, $o, ["amount" => "300.00", "method" => "cash"]); echo "R:paid\n"; }'
        .' catch (%6$s) { echo "R:refused\n"; } }',
        PurchaseOrder::class, $order->id, User::class, $this->s->managerA->id, PurchaseOrderService::class, ValidationException::class,
    );

    $results = array_count_values(runParallel(4, $code));

    expect($results['R:paid'])->toBe(3)->and($results['R:refused'])->toBe(5)
        ->and($order->fresh()->amount_paid)->toBe('900.00')
        ->and($order->fresh()->payment_status)->toBe('partial')
        ->and((string) DB::table('supplier_payments')->sum('amount'))->toBe('900.00');
});
