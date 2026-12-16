<?php

use App\Enums\MovementType;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $org = $this->s->organization->id;
    $this->screen = Product::factory()->create(['organization_id' => $org, 'name' => 'Galaxy A12 screen', 'sku' => 'SCR-1']);
    $this->battery = Product::factory()->create(['organization_id' => $org, 'name' => 'iPhone 11 battery', 'sku' => 'BAT-1']);

    $this->payload = fn (array $o = []) => [
        'branch_id' => $this->s->a->id,
        'reason' => 'Delivery without a purchase order',
        'items' => [
            ['product_id' => $this->screen->id, 'quantity' => 10, 'unit_cost' => '100.00'],
            ['product_id' => $this->battery->id, 'quantity' => 4, 'unit_cost' => '49.99'],
        ],
        ...$o,
    ];
    $this->receive = fn ($user, array $o = []) => $this->actingAs($user)->post(route('inventory.receiving.store'), ($this->payload)($o));
    $this->stock = fn (Product $p, $branch = null) => InventoryStock::withoutGlobalScopes()->where('branch_id', ($branch ?? $this->s->a)->id)->where('product_id', $p->id)->first();
});

it('receives stock, numbers the receipt and writes ledger lines that point at it', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->s->organization->id]);

    ($this->receive)($this->s->managerA, ['supplier_id' => $supplier->id, 'supplier_invoice_no' => 'INV-77', 'notes' => 'Two boxes'])
        ->assertRedirect();

    $receipt = PurchaseReceipt::withoutGlobalScopes()->with('items')->firstOrFail();
    expect($receipt->receipt_number)->toMatch('/^AAA-RC-\d{6}-0001$/')
        ->and($receipt->branch_id)->toBe($this->s->a->id)
        ->and($receipt->received_by)->toBe($this->s->managerA->id)
        ->and($receipt->supplier_id)->toBe($supplier->id)
        ->and($receipt->supplier_invoice_no)->toBe('INV-77')
        ->and($receipt->reason)->toBe('Delivery without a purchase order')
        ->and($receipt->items)->toHaveCount(2)
        ->and(($this->stock)($this->screen)->quantity_on_hand)->toBe(10)
        ->and((string) ($this->stock)($this->battery)->average_cost)->toBe('49.9900');

    $movements = InventoryMovement::withoutGlobalScopes()->orderBy('id')->get();
    expect($movements)->toHaveCount(2)
        ->and($movements->pluck('movement_type')->unique()->all())->toBe([MovementType::PurchaseReceipt])
        ->and($movements->pluck('reference_id')->unique()->all())->toBe([$receipt->id])
        ->and($movements->pluck('reference_type')->unique()->all())->toBe([PurchaseReceipt::class]);

    $this->assertDatabaseHas('audit_logs', ['event' => 'inventory.received', 'auditable_id' => $receipt->id, 'user_id' => $this->s->managerA->id]);
});

it('blends the cost of a second receipt into the average', function () {
    ($this->receive)($this->s->managerA, ['items' => [['product_id' => $this->screen->id, 'quantity' => 10, 'unit_cost' => '100.00']]]);
    ($this->receive)($this->s->managerA, ['items' => [['product_id' => $this->screen->id, 'quantity' => 10, 'unit_cost' => '200.00']]]);

    expect((string) ($this->stock)($this->screen)->average_cost)->toBe('150.0000')
        ->and(PurchaseReceipt::withoutGlobalScopes()->pluck('receipt_number')->unique())->toHaveCount(2);
});

it('lets the roles with inventory.receive receive and nobody else', function () {
    ($this->receive)($this->s->inventoryA)->assertRedirect();
    ($this->receive)($this->s->owner)->assertRedirect();

    foreach ([$this->s->cashierA, $this->s->technicianA] as $user) {
        ($this->receive)($user)->assertForbidden();
        $this->actingAs($user)->get(route('inventory.receiving.create'))->assertForbidden();
    }

    expect(PurchaseReceipt::withoutGlobalScopes()->count())->toBe(2);
});

it('refuses to receive into a branch the user does not work in', function () {
    ($this->receive)($this->s->managerA, ['branch_id' => $this->s->b->id])->assertSessionHasErrors('branch_id');

    expect(PurchaseReceipt::withoutGlobalScopes()->count())->toBe(0)
        ->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(0);

    // An all-branch owner may receive anywhere.
    ($this->receive)($this->s->owner, ['branch_id' => $this->s->b->id])->assertRedirect();
    expect(($this->stock)($this->screen, $this->s->b)->quantity_on_hand)->toBe(10);
});

it('validates the receipt', function (array $override, string $field) {
    ($this->receive)($this->s->managerA, $override)->assertSessionHasErrors($field);

    expect(PurchaseReceipt::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'no reason' => [['reason' => ''], 'reason'],
    'no items' => [['items' => []], 'items'],
    'zero quantity' => [['items' => [['product_id' => 1, 'quantity' => 0, 'unit_cost' => '10']]], 'items.0.quantity'],
    'fractional quantity' => [['items' => [['product_id' => 1, 'quantity' => 1.5, 'unit_cost' => '10']]], 'items.0.quantity'],
    'negative cost' => [['items' => [['product_id' => 1, 'quantity' => 1, 'unit_cost' => '-1']]], 'items.0.unit_cost'],
    'missing cost' => [['items' => [['product_id' => 1, 'quantity' => 1]]], 'items.0.unit_cost'],
    'unknown product' => [['items' => [['product_id' => 999999, 'quantity' => 1, 'unit_cost' => '10']]], 'items.0.product_id'],
    'unknown branch' => [['branch_id' => 999999], 'branch_id'],
]);

it('rejects duplicate products, inactive products and suppliers from another organization', function () {
    ($this->receive)($this->s->managerA, ['items' => [
        ['product_id' => $this->screen->id, 'quantity' => 1, 'unit_cost' => '1'],
        ['product_id' => $this->screen->id, 'quantity' => 2, 'unit_cost' => '1'],
    ]])->assertSessionHasErrors('items.0.product_id');

    $this->battery->update(['is_active' => false]);
    ($this->receive)($this->s->managerA, ['items' => [['product_id' => $this->battery->id, 'quantity' => 1, 'unit_cost' => '1']]])
        ->assertSessionHasErrors('items.0.product_id');

    $foreign = Supplier::factory()->create();
    ($this->receive)($this->s->managerA, ['supplier_id' => $foreign->id])->assertSessionHasErrors('supplier_id');

    expect(PurchaseReceipt::withoutGlobalScopes()->count())->toBe(0);
});

it('never lets a receipt or its lines be changed or deleted', function () {
    ($this->receive)($this->s->managerA);
    $receipt = PurchaseReceipt::withoutGlobalScopes()->with('items')->firstOrFail();

    expect(fn () => $receipt->update(['reason' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $receipt->delete())->toThrow(LogicException::class)
        ->and(fn () => $receipt->items->first()->update(['quantity' => 99]))->toThrow(LogicException::class)
        ->and(fn () => $receipt->items->first()->delete())->toThrow(LogicException::class);
});

it('lists and shows receipts only for the current branch', function () {
    ($this->receive)($this->s->managerA);
    ($this->receive)($this->s->managerB, ['branch_id' => $this->s->b->id]);
    $foreign = PurchaseReceipt::withoutGlobalScopes()->where('branch_id', $this->s->b->id)->firstOrFail();
    $own = PurchaseReceipt::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->firstOrFail();

    $this->actingAs($this->s->managerA)->get(route('inventory.receiving.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/receiving/Index')
            ->where('receipts.total', 1)->where('receipts.data.0.receipt_number', $own->receipt_number)
            ->where('receipts.data.0.units', 14)
            // 10 x 100.00 + 4 x 49.99 = 1199.96
            ->where('receipts.data.0.value', '1199.96'));

    $this->get(route('inventory.receiving.show', $own))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/receiving/Show')
            ->where('receipt.receipt_number', $own->receipt_number)->where('receipt.items.0.line_total', '1000.00'));
    $this->get(route('inventory.receiving.show', $foreign))->assertNotFound();

    $this->actingAs($this->s->cashierA)->get(route('inventory.receiving.index'))->assertForbidden();
});

it('filters receipts by search text', function () {
    ($this->receive)($this->s->managerA, ['supplier_invoice_no' => 'ABC-123']);
    ($this->receive)($this->s->managerA, ['supplier_invoice_no' => 'ZZZ-999']);

    $this->actingAs($this->s->managerA)->get(route('inventory.receiving.index', ['search' => 'abc']))
        ->assertInertia(fn (Assert $page) => $page->where('receipts.total', 1)->where('receipts.data.0.supplier_invoice_no', 'ABC-123'));
});

it('finds products for the stock forms, with cost and on-hand only for those who may see them', function () {
    ($this->receive)($this->s->managerA);
    $url = fn (array $q) => route('inventory.products.search', $q);

    $this->actingAs($this->s->managerA)->getJson($url(['q' => 'galaxy', 'branch_id' => $this->s->a->id]))->assertOk()
        ->assertJsonPath('products.0.sku', 'SCR-1')->assertJsonPath('products.0.on_hand', 10)
        ->assertJsonPath('products.0.avg_cost', '100.0000');

    $this->actingAs($this->s->cashierA)->getJson($url(['q' => 'galaxy', 'branch_id' => $this->s->a->id]))->assertOk()
        ->assertJsonPath('products.0.on_hand', null)->assertJsonPath('products.0.avg_cost', null)->assertJsonPath('products.0.cost_price', null);

    $this->actingAs($this->s->managerA)->getJson($url(['q' => 'galaxy', 'branch_id' => $this->s->b->id]))->assertNotFound();
    $this->getJson($url(['q' => 'g']))->assertUnprocessable();
});

it('shows the receiving screens', function () {
    $this->actingAs($this->s->managerA)->get(route('inventory.receiving.create'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/receiving/Create')->where('currentBranchId', $this->s->a->id));
});
