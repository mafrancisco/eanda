<?php

use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\SettingsService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $org = $this->s->organization->id;
    $this->screen = Product::factory()->create(['organization_id' => $org, 'name' => 'Galaxy A12 screen', 'sku' => 'SCR-1']);
    $this->battery = Product::factory()->create(['organization_id' => $org, 'name' => 'iPhone 11 battery', 'sku' => 'BAT-1']);
    $this->supplier = Supplier::factory()->create(['organization_id' => $org, 'name' => 'Parts Hub', 'is_active' => true]);

    $this->payload = fn (array $o = []) => [
        'branch_id' => $this->s->a->id,
        'supplier_id' => $this->supplier->id,
        'items' => [
            ['product_id' => $this->screen->id, 'quantity' => 10, 'unit_cost' => '100.00'],
            ['product_id' => $this->battery->id, 'quantity' => 4, 'unit_cost' => '50.00'],
        ],
        ...$o,
    ];
    // Ordered total is 1,200.00.
    $this->draft = function ($user = null): PurchaseOrder {
        test()->actingAs($user ?? $this->s->managerA)->post(route('purchasing.orders.store'), ($this->payload)())->assertSessionHasNoErrors();

        return PurchaseOrder::query()->latest('id')->firstOrFail();
    };
    $this->threshold = fn (string $amount) => app(SettingsService::class)->update($this->s->organization, 'purchasing', ['approval_threshold' => $amount]);
    $this->stock = fn (Product $p) => InventoryStock::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->where('product_id', $p->id)->first();
});

it('saves a draft with a number, totals and a supplier snapshot', function () {
    $order = ($this->draft)();

    expect($order->po_number)->toContain('PO-')->and($order->status)->toBe(PurchaseOrder::DRAFT)
        ->and($order->grand_total)->toBe('1200.00')->and($order->items()->count())->toBe(2)
        ->and($order->supplier_snapshot['name'])->toBe('Parts Hub');
    $this->assertDatabaseHas('audit_logs', ['event' => 'purchase_order.created', 'auditable_id' => $order->id]);
});

it('edits a draft but not an order that has been placed', function () {
    $order = ($this->draft)();

    $this->put(route('purchasing.orders.update', $order), ($this->payload)(['items' => [['product_id' => $this->screen->id, 'quantity' => 1, 'unit_cost' => '10.00']]]))->assertSessionHasNoErrors();
    expect($order->fresh()->grand_total)->toBe('10.00')->and($order->items()->count())->toBe(1);

    $this->post(route('purchasing.orders.submit', $order))->assertSessionHasNoErrors();
    $this->put(route('purchasing.orders.update', $order), ($this->payload)())->assertSessionHasErrors('order');
    expect($order->fresh()->grand_total)->toBe('10.00');
});

it('places an order straight away when it is at or under the threshold', function () {
    ($this->threshold)('1200.00');
    $order = ($this->draft)();

    $this->post(route('purchasing.orders.submit', $order))->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe(PurchaseOrder::ORDERED)->and($order->fresh()->ordered_at)->not->toBeNull();
});

it('holds an order above the threshold until another manager approves it', function () {
    ($this->threshold)('1000.00');
    $order = ($this->draft)();

    $this->post(route('purchasing.orders.submit', $order))->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe(PurchaseOrder::PENDING_APPROVAL);

    // The creator cannot approve their own order.
    $this->post(route('purchasing.orders.approve', $order))->assertSessionHasErrors('order');
    expect($order->fresh()->status)->toBe(PurchaseOrder::PENDING_APPROVAL);

    // Staff without the permission cannot approve at all.
    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.approve', $order))->assertForbidden();

    $this->actingAs($this->s->owner)->post(route('purchasing.orders.approve', $order))->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe(PurchaseOrder::ORDERED)->and($order->fresh()->approved_by)->toBe($this->s->owner->id);
});

it('sends a rejected order back to draft with the reason', function () {
    ($this->threshold)('0.00');
    $order = ($this->draft)();
    $this->post(route('purchasing.orders.submit', $order));

    $this->actingAs($this->s->owner)->post(route('purchasing.orders.reject', $order), ['note' => 'Price too high'])->assertSessionHasNoErrors();
    $this->post(route('purchasing.orders.reject', $order), ['note' => 'again'])->assertSessionHasErrors('order');

    expect($order->fresh()->status)->toBe(PurchaseOrder::DRAFT)->and($order->fresh()->decision_note)->toBe('Price too high');
});

it('receives goods in parts, adds stock and completes the order', function () {
    ($this->threshold)('5000.00');
    $order = ($this->draft)();
    $this->post(route('purchasing.orders.submit', $order));
    [$screenLine, $batteryLine] = [$order->items()->where('product_id', $this->screen->id)->first(), $order->items()->where('product_id', $this->battery->id)->first()];

    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.receive', $order), [
        'supplier_invoice_no' => 'INV-77',
        'lines' => [$screenLine->id => ['quantity' => 6], $batteryLine->id => ['quantity' => 0]],
    ])->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe(PurchaseOrder::PARTIALLY_RECEIVED)
        ->and(($this->stock)($this->screen)->quantity_on_hand)->toBe(6)
        ->and($screenLine->fresh()->quantity_received)->toBe(6);
    $this->assertDatabaseHas('purchase_receipts', ['purchase_order_id' => $order->id, 'supplier_invoice_no' => 'INV-77']);

    $this->post(route('purchasing.orders.receive', $order), [
        'lines' => [$screenLine->id => ['quantity' => 4], $batteryLine->id => ['quantity' => 4]],
    ])->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe(PurchaseOrder::RECEIVED)
        ->and(($this->stock)($this->screen)->quantity_on_hand)->toBe(10)
        ->and(($this->stock)($this->battery)->quantity_on_hand)->toBe(4);
});

it('refuses to receive more than is outstanding or against an order not placed', function () {
    ($this->threshold)('5000.00');
    $order = ($this->draft)();
    $line = $order->items()->where('product_id', $this->screen->id)->first();

    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.receive', $order), ['lines' => [$line->id => ['quantity' => 1]]])->assertSessionHasErrors('order');

    $this->actingAs($this->s->managerA)->post(route('purchasing.orders.submit', $order));
    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.receive', $order), ['lines' => [$line->id => ['quantity' => 11]]])
        ->assertSessionHasErrors("lines.{$line->id}.quantity");
    $this->post(route('purchasing.orders.receive', $order), ['lines' => [$line->id => ['quantity' => 0]]])->assertSessionHasErrors('lines');

    expect(($this->stock)($this->screen))->toBeNull()->and($order->fresh()->status)->toBe(PurchaseOrder::ORDERED);
});

it('records supplier payments up to the total and never above it', function () {
    ($this->threshold)('5000.00');
    $order = ($this->draft)();

    // Nothing can be paid before the order is placed.
    $this->post(route('purchasing.orders.pay', $order), ['amount' => '100.00', 'method' => 'cash'])->assertSessionHasErrors('order');

    $this->post(route('purchasing.orders.submit', $order));
    $this->post(route('purchasing.orders.pay', $order), ['amount' => '700.00', 'method' => 'bank_transfer', 'reference_no' => 'TRX-1'])->assertSessionHasNoErrors();
    expect($order->fresh()->payment_status)->toBe('partial')->and($order->fresh()->amount_paid)->toBe('700.00');

    $this->post(route('purchasing.orders.pay', $order), ['amount' => '500.01', 'method' => 'cash'])->assertSessionHasErrors('amount');
    $this->post(route('purchasing.orders.pay', $order), ['amount' => '500.00', 'method' => 'cash'])->assertSessionHasNoErrors();
    expect($order->fresh()->payment_status)->toBe('paid')->and(SupplierPayment::query()->count())->toBe(2);

    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.pay', $order), ['amount' => '1.00', 'method' => 'cash'])->assertForbidden();
});

it('cancels only before anything is received or paid', function () {
    ($this->threshold)('5000.00');
    $order = ($this->draft)();
    $this->post(route('purchasing.orders.submit', $order));

    // A manager of the branch may cancel a placed order, inventory staff may not.
    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.cancel', $order), [])->assertForbidden();

    $this->actingAs($this->s->managerA)->post(route('purchasing.orders.pay', $order), ['amount' => '10.00', 'method' => 'cash']);
    $this->post(route('purchasing.orders.cancel', $order), ['note' => 'changed mind'])->assertSessionHasErrors('order');
    expect($order->fresh()->status)->toBe(PurchaseOrder::ORDERED);

    $other = ($this->draft)();
    $this->post(route('purchasing.orders.cancel', $other), ['note' => 'duplicate'])->assertSessionHasNoErrors();
    expect($other->fresh()->status)->toBe(PurchaseOrder::CANCELLED);
});

it('closes a partly received order short', function () {
    ($this->threshold)('5000.00');
    $order = ($this->draft)();
    $this->post(route('purchasing.orders.submit', $order));
    $line = $order->items()->where('product_id', $this->screen->id)->first();
    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.receive', $order), ['lines' => [$line->id => ['quantity' => 3]]]);

    $this->actingAs($this->s->inventoryA)->post(route('purchasing.orders.close', $order), ['note' => 'Out of stock'])->assertForbidden();
    $this->actingAs($this->s->managerA)->post(route('purchasing.orders.close', $order), ['note' => 'Out of stock'])->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe(PurchaseOrder::RECEIVED)->and(($this->stock)($this->screen)->quantity_on_hand)->toBe(3);
});

it('keeps orders inside the users branches and organization', function () {
    $order = ($this->draft)();

    $this->actingAs($this->s->managerB)->get(route('purchasing.orders.show', $order))->assertNotFound();
    $this->post(route('purchasing.orders.submit', $order))->assertNotFound();
    $this->post(route('purchasing.orders.store'), ($this->payload)())->assertSessionHasErrors('branch_id');

    $this->actingAs($this->s->cashierA)->get(route('purchasing.orders.index'))->assertForbidden();
    $this->post(route('purchasing.orders.store'), ($this->payload)())->assertForbidden();
});

it('validates an order', function (array $override, string $field) {
    $this->actingAs($this->s->managerA)->post(route('purchasing.orders.store'), ($this->payload)($override))->assertSessionHasErrors($field);

    expect(PurchaseOrder::query()->count())->toBe(0);
})->with([
    'no supplier' => [['supplier_id' => null], 'supplier_id'],
    'no items' => [['items' => []], 'items'],
    'zero quantity' => [['items' => [['product_id' => 1, 'quantity' => 0, 'unit_cost' => '1.00']]], 'items.0.quantity'],
    'negative cost' => [['items' => [['product_id' => 1, 'quantity' => 1, 'unit_cost' => '-1']]], 'items.0.unit_cost'],
]);

it('lists orders and shows one with what the user may do', function () {
    ($this->threshold)('5000.00');
    $order = ($this->draft)();

    $this->get(route('purchasing.orders.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('purchasing/orders/Index')->where('orders.total', 1)->where('can.create', true));
    $this->get(route('purchasing.orders.show', $order))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('purchasing/orders/Show')->where('order.status', 'draft')->where('can.submit', true)->where('can.receive', false));
    $this->get(route('purchasing.orders.edit', $order))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('purchasing/orders/Form')->has('order.items', 2));
    $this->get(route('purchasing.orders.create'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('purchasing/orders/Form')->where('order', null));
});
