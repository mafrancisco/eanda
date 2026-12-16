<?php

use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->screen = Product::factory()->create(['organization_id' => $this->org, 'name' => 'Galaxy screen', 'sku' => 'SCR-1']);
    $this->battery = Product::factory()->create(['organization_id' => $this->org, 'name' => 'iPhone battery', 'sku' => 'BAT-1']);
    $this->supplier = Supplier::factory()->create(['organization_id' => $this->org, 'code' => 'SUP-001', 'name' => 'Parts Hub']);

    $this->payload = fn (array $o = []) => ['code' => 'sup-002', 'name' => 'Cebu Wholesale', 'phone' => '0917 123 4567', 'email' => 'sales@cebu.test', 'is_active' => true, ...$o];
    $this->line = fn ($user, ?Supplier $supplier = null, array $o = []) => $this->actingAs($user)->post(route('suppliers.products.save', $supplier ?? $this->supplier), [
        'product_id' => $this->screen->id, 'supplier_sku' => 'GX-12', 'last_cost' => '95.50', 'lead_time_days' => 3, ...$o,
    ]);
});

it('lets only the owner create and edit suppliers, and tidies the code', function () {
    $this->actingAs($this->s->owner)->post(route('suppliers.store'), ($this->payload)())->assertRedirect()->assertSessionHasNoErrors();

    $created = Supplier::query()->where('name', 'Cebu Wholesale')->firstOrFail();
    expect($created->code)->toBe('SUP-002')->and($created->is_active)->toBeTrue()->and($created->organization_id)->toBe($this->org);
    $this->assertDatabaseHas('audit_logs', ['event' => 'supplier.created', 'auditable_id' => $created->id, 'auditable_type' => Supplier::class]);

    $this->put(route('suppliers.update', $created), ($this->payload)(['name' => 'Cebu Wholesale Inc', 'payment_terms' => '30 days']))->assertSessionHasNoErrors();
    expect($created->fresh()->name)->toBe('Cebu Wholesale Inc')->and($created->fresh()->payment_terms)->toBe('30 days');

    foreach ([$this->s->managerA, $this->s->inventoryA, $this->s->cashierA, $this->s->technicianA] as $user) {
        $this->actingAs($user)->post(route('suppliers.store'), ($this->payload)(['code' => 'X-1']))->assertForbidden();
        $this->actingAs($user)->get(route('suppliers.create'))->assertForbidden();
        $this->put(route('suppliers.update', $created), ($this->payload)())->assertForbidden();
        $this->patch(route('suppliers.status', $created), ['is_active' => false])->assertForbidden();
    }
    expect(Supplier::query()->count())->toBe(2);
});

it('suggests the next supplier code', function () {
    $this->actingAs($this->s->owner)->get(route('suppliers.create'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('purchasing/suppliers/Form')->where('suggestedCode', 'SUP-002')->where('supplier', null));
});

it('validates a supplier and keeps codes unique within the organization', function (array $override, string $field) {
    $this->actingAs($this->s->owner)->post(route('suppliers.store'), ($this->payload)($override))->assertSessionHasErrors($field);

    expect(Supplier::query()->count())->toBe(1);
})->with([
    'no name' => [['name' => ''], 'name'],
    'no code' => [['code' => ''], 'code'],
    'code in use' => [['code' => 'sup-001'], 'code'],
    'bad characters in code' => [['code' => 'SUP 9!'], 'code'],
    'bad phone' => [['phone' => 'call me'], 'phone'],
    'bad email' => [['email' => 'not-an-email'], 'email'],
]);

it('lets another organization reuse a code but never see the supplier', function () {
    $other = Supplier::factory()->create(['code' => 'SUP-001', 'name' => 'Rival Parts']);

    $this->actingAs($this->s->owner)->post(route('suppliers.store'), ($this->payload)(['code' => 'sup-009']))->assertSessionHasNoErrors();
    $this->get(route('suppliers.show', $other))->assertNotFound();
    $this->get(route('suppliers.edit', $other))->assertNotFound();
    $this->put(route('suppliers.update', $other), ($this->payload)())->assertNotFound();
    $this->get(route('suppliers.index'))->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 2));
});

it('deactivates and reactivates a supplier', function () {
    $this->actingAs($this->s->owner)->patch(route('suppliers.status', $this->supplier), ['is_active' => false])->assertSessionHasNoErrors();
    expect($this->supplier->fresh()->is_active)->toBeFalse();

    $this->patch(route('suppliers.status', $this->supplier), ['is_active' => true]);
    expect($this->supplier->fresh()->is_active)->toBeTrue();
});

it('lists and filters suppliers for the people who may see them', function () {
    Supplier::factory()->create(['organization_id' => $this->org, 'code' => 'SUP-002', 'name' => 'Cebu Wholesale', 'is_active' => false, 'phone' => '0999 111 2222']);
    ($this->line)($this->s->owner);

    foreach ([$this->s->managerA, $this->s->inventoryA, $this->s->owner] as $user) {
        $this->actingAs($user)->get(route('suppliers.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('purchasing/suppliers/Index')->where('suppliers.total', 2)->where('suppliers.data.1.name', 'Parts Hub')->where('suppliers.data.1.products', 1));
    }

    $this->get(route('suppliers.index', ['search' => 'cebu']))->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 1));
    $this->get(route('suppliers.index', ['search' => '0999']))->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 1));
    $this->get(route('suppliers.index', ['status' => 'inactive']))->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 1)->where('suppliers.data.0.code', 'SUP-002'));
    $this->get(route('suppliers.index', ['status' => 'bogus']))->assertSessionHasErrors('status');

    $this->actingAs($this->s->managerA)->get(route('suppliers.index'))->assertInertia(fn (Assert $page) => $page->where('can.manage', false));
    $this->actingAs($this->s->owner)->get(route('suppliers.index'))->assertInertia(fn (Assert $page) => $page->where('can.manage', true));

    foreach ([$this->s->cashierA, $this->s->technicianA] as $user) {
        $this->actingAs($user)->get(route('suppliers.index'))->assertForbidden();
        $this->get(route('suppliers.show', $this->supplier))->assertForbidden();
    }
});

it('adds, updates and removes catalog lines, and records each in the audit trail', function () {
    ($this->line)($this->s->owner)->assertSessionHasNoErrors();
    $line = SupplierProduct::query()->where('supplier_id', $this->supplier->id)->firstOrFail();
    expect($line->product_id)->toBe($this->screen->id)->and($line->supplier_sku)->toBe('GX-12')->and($line->last_cost)->toBe('95.50')->and($line->lead_time_days)->toBe(3);
    $this->assertDatabaseHas('audit_logs', ['event' => 'supplier.catalog_saved', 'auditable_id' => $this->supplier->id]);

    // The same product again changes the line instead of adding a second one.
    ($this->line)($this->s->owner, null, ['last_cost' => '99.00', 'lead_time_days' => null])->assertSessionHasNoErrors();
    expect(SupplierProduct::query()->count())->toBe(1)->and($line->fresh()->last_cost)->toBe('99.00')->and($line->fresh()->lead_time_days)->toBeNull();

    $this->delete(route('suppliers.products.remove', [$this->supplier, $this->screen]))->assertSessionHasNoErrors();
    expect(SupplierProduct::query()->count())->toBe(0);
    $this->assertDatabaseHas('audit_logs', ['event' => 'supplier.catalog_removed', 'auditable_id' => $this->supplier->id]);

    $this->delete(route('suppliers.products.remove', [$this->supplier, $this->screen]))->assertNotFound();
});

it('validates catalog lines and keeps products from other organizations out', function (array $override, string $field) {
    ($this->line)($this->s->owner, null, $override)->assertSessionHasErrors($field);

    expect(SupplierProduct::query()->count())->toBe(0);
})->with([
    'no cost' => [['last_cost' => ''], 'last_cost'],
    'negative cost' => [['last_cost' => '-1'], 'last_cost'],
    'too many decimals' => [['last_cost' => '1.234'], 'last_cost'],
    'long lead time' => [['lead_time_days' => 400], 'lead_time_days'],
    'unknown product' => [['product_id' => 999999], 'product_id'],
]);

it('only lets the owner change the catalog', function () {
    $foreign = Product::factory()->create();
    ($this->line)($this->s->owner, null, ['product_id' => $foreign->id])->assertSessionHasErrors('product_id');

    foreach ([$this->s->managerA, $this->s->inventoryA] as $user) {
        ($this->line)($user)->assertForbidden();
    }
    ($this->line)($this->s->owner);
    $this->actingAs($this->s->managerA)->delete(route('suppliers.products.remove', [$this->supplier, $this->screen]))->assertForbidden();
    expect(SupplierProduct::query()->count())->toBe(1);
});

it('shows the catalog and hides cost from someone who may not see costs', function () {
    ($this->line)($this->s->owner);

    $this->actingAs($this->s->managerA)->get(route('suppliers.show', $this->supplier))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('purchasing/suppliers/Show')
            ->where('supplier.catalog.0.sku', 'SCR-1')->where('supplier.catalog.0.last_cost', '95.50')->where('supplier.catalog.0.supplier_sku', 'GX-12')
            ->where('can.manage', false)->where('can.cost', true));

    $this->s->cashierA->givePermissionTo('suppliers.view');
    $this->actingAs($this->s->cashierA)->get(route('suppliers.show', $this->supplier))
        ->assertInertia(fn (Assert $page) => $page->where('supplier.catalog.0.last_cost', null)->where('can.cost', false)->where('can.history', false)->where('receipts', []));
});

it('keeps the supplier price current when stock is received from them', function () {
    ($this->line)($this->s->owner, null, ['last_cost' => '90.00']);

    $this->actingAs($this->s->managerA)->post(route('inventory.receiving.store'), [
        'branch_id' => $this->s->a->id, 'reason' => 'Delivery', 'supplier_id' => $this->supplier->id, 'supplier_invoice_no' => 'INV-5',
        'items' => [
            ['product_id' => $this->screen->id, 'quantity' => 4, 'unit_cost' => '97.25'],
            ['product_id' => $this->battery->id, 'quantity' => 2, 'unit_cost' => '48.00'],
        ],
    ])->assertSessionHasNoErrors();

    $lines = SupplierProduct::query()->where('supplier_id', $this->supplier->id)->get()->keyBy('product_id');
    expect($lines)->toHaveCount(2)
        ->and($lines[$this->screen->id]->last_cost)->toBe('97.25')
        // Their own SKU is not touched by a receipt.
        ->and($lines[$this->screen->id]->supplier_sku)->toBe('GX-12')
        ->and($lines[$this->battery->id]->last_cost)->toBe('48.00');

    // A receipt without a supplier leaves every catalog alone.
    $this->post(route('inventory.receiving.store'), ['branch_id' => $this->s->a->id, 'reason' => 'Walk-in', 'items' => [['product_id' => $this->screen->id, 'quantity' => 1, 'unit_cost' => '10.00']]]);
    expect($lines[$this->screen->id]->fresh()->last_cost)->toBe('97.25');
});

it('lists recent receipts from the supplier for people who may see inventory history', function () {
    $this->actingAs($this->s->managerA)->post(route('inventory.receiving.store'), [
        'branch_id' => $this->s->a->id, 'reason' => 'Delivery', 'supplier_id' => $this->supplier->id, 'supplier_invoice_no' => 'INV-5',
        'items' => [['product_id' => $this->screen->id, 'quantity' => 4, 'unit_cost' => '97.25']],
    ]);

    $this->get(route('suppliers.show', $this->supplier))->assertInertia(fn (Assert $page) => $page
        ->has('receipts', 1)->where('receipts.0.units', 4)->where('receipts.0.supplier_invoice_no', 'INV-5')->where('receipts.0.branch', 'AAA'));

    // Branch B's manager does not see branch A's receipt.
    $this->actingAs($this->s->managerB)->get(route('suppliers.show', $this->supplier))->assertInertia(fn (Assert $page) => $page->has('receipts', 0));
});

it('lets a product have a usual supplier, chosen only by people who may see suppliers', function () {
    $body = fn (array $o = []) => [
        'sku' => 'SCR-1', 'name' => 'Galaxy screen', 'category_id' => $this->screen->category_id, 'selling_price' => '200.00',
        'reorder_level' => 3, 'unit' => 'pc', 'is_active' => true, '_method' => 'POST', ...$o,
    ];

    $this->actingAs($this->s->inventoryA)->post(route('catalog.products.update', $this->screen), $body(['supplier_id' => $this->supplier->id]))->assertSessionHasNoErrors();
    expect($this->screen->fresh()->supplier_id)->toBe($this->supplier->id);

    $this->get(route('catalog.products.edit', $this->screen))->assertInertia(fn (Assert $page) => $page
        ->where('product.supplier_id', $this->supplier->id)->where('suppliers.0.label', 'Parts Hub'));

    // Someone who manages products but cannot see suppliers neither sees the list nor wipes the choice.
    $this->s->cashierA->givePermissionTo('products.manage');
    $this->actingAs($this->s->cashierA)->get(route('catalog.products.edit', $this->screen))->assertInertia(fn (Assert $page) => $page->where('suppliers', []));
    $this->post(route('catalog.products.update', $this->screen), $body(['name' => 'Galaxy screen v2']))->assertSessionHasNoErrors();
    expect($this->screen->fresh()->supplier_id)->toBe($this->supplier->id)->and($this->screen->fresh()->name)->toBe('Galaxy screen v2');

    // A supplier from another organization is refused.
    $this->actingAs($this->s->inventoryA)->post(route('catalog.products.update', $this->screen), $body(['supplier_id' => Supplier::factory()->create()->id]))->assertSessionHasErrors('supplier_id');
});
