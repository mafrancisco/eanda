<?php

/**
 * Phase 6 (task 6.2). `cash:reconcile-check` passes on honest records and names each kind of damage.
 */

use App\Enums\MovementType;
use App\Models\CashDrawer;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Supplier;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\PurchaseOrderService;
use App\Services\RepairBilling;
use App\Services\StockReceivingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->s = scenario();
    $org = $this->s->organization->id;
    $product = Product::factory()->create(['organization_id' => $org, 'selling_price' => '250.00']);
    app(InventoryService::class)->move($this->s->owner, $this->s->a, $product, MovementType::PurchaseReceipt, 20, $this->s->a, '100.00');
    $customer = Customer::factory()->create(['organization_id' => $org]);

    // A sale paid in full, one part paid, a closed drawer.
    $this->paid = ringUp($this->s->cashierA, $this->s->a, [['type' => 'product', 'id' => $product->id, 'quantity' => 2]]);
    $this->owed = ringUp($this->s->cashierA, $this->s->a, [['type' => 'product', 'id' => $product->id, 'quantity' => 1]], '100.00', $customer->id);
    $drawers = app(CashDrawerService::class);
    $drawer = $drawers->openFor($this->s->cashierA, $this->s->a->id);
    $this->drawer = $drawers->close($this->s->cashierA, $drawer, (string) $drawers->expected($drawer), null);

    // A repair with a bill and a payment.
    Auth::guard()->setUser($this->s->cashierA);
    $this->job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'estimated_cost' => '800.00', 'balance' => '800.00']);
    $billing = app(RepairBilling::class);
    $billing->sync($this->job);
    $gcash = PaymentMethod::withoutGlobalScopes()->where('organization_id', $org)->where('code', 'gcash')->firstOrFail();
    $billing->takePayment($this->s->cashierA, $this->job->fresh(), $gcash, '300.00', null, 'GC1');

    // A purchase order, received and part paid.
    $supplier = Supplier::factory()->create(['organization_id' => $org]);
    $orders = app(PurchaseOrderService::class);
    Auth::guard()->setUser($this->s->owner);
    $this->order = $orders->submit($this->s->owner, $orders->create($this->s->owner, $this->s->a, ['supplier_id' => $supplier->id], [['product_id' => $product->id, 'quantity' => 4, 'unit_cost' => '90.00']]));
    $item = $this->order->items()->firstOrFail();
    app(StockReceivingService::class)->receiveOrder($this->s->owner, $this->order->fresh(), [$item->id => ['quantity' => 4]], null, null);
    $orders->recordPayment($this->s->owner, $this->order->fresh(), ['amount' => '100.00', 'method' => 'bank_transfer']);
    Auth::guard()->forgetUser();
});

it('passes when every money record agrees', function () {
    $this->artisan('cash:reconcile-check')->expectsOutputToContain('Money records agree')->assertSuccessful();
    expectMoneyToAddUp();
});

it('names each kind of damage', function (Closure $damage, string $message) {
    $damage($this);

    $this->artisan('cash:reconcile-check')->expectsOutputToContain($message)->assertFailed();
})->with([
    'amount paid' => [fn ($t) => DB::table('transactions')->where('id', $t->paid->id)->update(['amount_paid' => '1.00']), 'its payments add up to'],
    'balance' => [fn ($t) => DB::table('transactions')->where('id', $t->owed->id)->update(['balance' => '0.00']), 'does not follow from its total'],
    'line total' => [fn ($t) => DB::table('transaction_items')->where('transaction_id', $t->paid->id)->update(['line_total' => '1.00']), 'its lines add up to'],
    'drawer expected cash' => [fn ($t) => DB::table('cash_drawers')->where('id', $t->drawer->id)->update(['expected_cash' => '1.00']), 'its ledger adds up to'],
    'drawer variance' => [fn ($t) => DB::table('cash_drawers')->where('id', $t->drawer->id)->update(['variance' => '5.00']), 'is not the count less the expected cash'],
    'cash payment without a ledger line' => [fn ($t) => DB::table('payments')->where('transaction_id', $t->paid->id)->update(['amount' => '7.00']), 'drawer ledger has no matching in line'],
    'repair job' => [fn ($t) => DB::table('repair_jobs')->where('id', $t->job->id)->update(['balance' => '1.00']), 'differ from its bill'],
    'supplier payments' => [fn ($t) => DB::table('purchase_orders')->where('id', $t->order->id)->update(['amount_paid' => '0.00']), 'its supplier payments add up to'],
    'received quantity' => [fn ($t) => DB::table('purchase_order_items')->where('purchase_order_id', $t->order->id)->update(['quantity_received' => 1]), 'received quantity its receipts'],
]);

it('checks one organization when asked', function () {
    DB::table('transactions')->where('id', $this->paid->id)->update(['amount_paid' => '1.00']);

    $this->artisan('cash:reconcile-check', ['--organization' => $this->s->organization->id + 1])->assertSuccessful();
    $this->artisan('cash:reconcile-check', ['--organization' => $this->s->organization->id])->assertFailed();
    expect(CashDrawer::withoutGlobalScopes()->count())->toBe(1);
});
