<?php

use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\InventoryService;
use App\Services\SettingsService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->service = app(InventoryService::class);
    $org = $this->s->organization->id;

    $this->screens = ProductCategory::factory()->create(['organization_id' => $org, 'name' => 'Screens']);
    $this->batteries = ProductCategory::factory()->create(['organization_id' => $org, 'name' => 'Batteries']);
    $this->screen = Product::factory()->create(['organization_id' => $org, 'name' => 'Galaxy A12 screen', 'sku' => 'SCR-1', 'category_id' => $this->screens->id, 'reorder_level' => 3]);
    $this->battery = Product::factory()->create(['organization_id' => $org, 'name' => 'iPhone 11 battery', 'sku' => 'BAT-1', 'category_id' => $this->batteries->id, 'reorder_level' => 5]);
    $this->cable = Product::factory()->create(['organization_id' => $org, 'name' => 'USB cable', 'sku' => 'CAB-1', 'category_id' => $this->batteries->id, 'reorder_level' => 2]);

    $this->stock = fn (Product $p, Branch $branch, int $qty, string $cost) => $this->service->move(
        $this->s->managerA, $branch, $p, MovementType::PurchaseReceipt, $qty, $branch, $cost,
    );

    // Branch A: screen 10 @ 100 (in stock), battery 4 @ 50 (low), cable none (out).
    ($this->stock)($this->screen, $this->s->a, 10, '100.00');
    ($this->stock)($this->battery, $this->s->a, 4, '50.00');
    // Branch B holds stock too, which branch A staff must never see.
    ($this->stock)($this->screen, $this->s->b, 7, '200.00');
});

function rows(Assert $page): array
{
    return collect($page->toArray()['props']['products']['data'])->keyBy('sku')->all();
}

it('shows managers on-hand quantities, cost and value for their own branch only', function () {
    $this->actingAs($this->s->managerA)->get(route('inventory.stocks.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('inventory/Stocks')
            ->where('scope.branch', 'Alpha')->where('scope.consolidated', false)
            ->where('can.detail', true)->where('can.cost', true)
            ->where('summary.units', 14)->where('summary.value', '1200.00')
            ->where('summary.out', 1)->where('summary.low', 1)
            ->where('products.data.0.sku', 'SCR-1')
            ->where('products.data.0.on_hand', 10)->where('products.data.0.available', 10)
            ->where('products.data.0.avg_cost', '100.0000')->where('products.data.0.value', '1000.00')
            ->where('products.data.0.state', 'in'));
});

it('shows cashiers and technicians availability only', function () {
    foreach ([$this->s->cashierA, $this->s->technicianA] as $user) {
        $this->actingAs($user)->get(route('inventory.stocks.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.detail', false)->where('can.cost', false)
                ->where('summary.value', null)
                ->where('products.data.0.available', 10)
                ->where('products.data.0.on_hand', null)->where('products.data.0.reserved', null)
                ->where('products.data.0.avg_cost', null)->where('products.data.0.value', null));
    }
});

it('classifies stock as in, low or out and filters by it', function () {
    $this->actingAs($this->s->managerA);

    $this->get(route('inventory.stocks.index'))->assertInertia(fn (Assert $page) => $page
        ->where('products.data.0.state', 'in')->where('products.data.1.state', 'low')->where('products.data.2.state', 'out'));

    foreach (['low' => ['BAT-1'], 'out' => ['CAB-1'], 'in' => ['SCR-1']] as $status => $skus) {
        $this->get(route('inventory.stocks.index', ['status' => $status]))->assertInertia(fn (Assert $page) => $page
            ->where('products.total', count($skus))->where('products.data.0.sku', $skus[0]));
    }
});

it('filters by search text and category and keeps the summary on the filtered set', function () {
    $this->actingAs($this->s->managerA);

    $this->get(route('inventory.stocks.index', ['search' => 'iphone']))->assertInertia(fn (Assert $page) => $page
        ->where('products.total', 1)->where('summary.units', 4)->where('summary.value', '200.00'));

    $this->get(route('inventory.stocks.index', ['category' => $this->batteries->id]))->assertInertia(fn (Assert $page) => $page
        ->where('products.total', 2)->where('summary.units', 4));
});

it('lists inactive products only while they still hold stock', function () {
    $this->battery->update(['is_active' => false]);
    $this->cable->update(['is_active' => false]);

    $this->actingAs($this->s->managerA)->get(route('inventory.stocks.index'))->assertInertia(fn (Assert $page) => $page
        ->where('products.total', 2));   // screen (active) and battery (inactive but 4 on hand); cable is gone
});

it('consolidates every branch for an all-branch user and shows where the stock sits', function () {
    $this->actingAs($this->s->owner)->post(route('branch.switch'), ['branch_id' => null]);

    $this->get(route('inventory.stocks.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('scope.consolidated', true)
        ->where('summary.units', 21)
        // 10 x 100 + 4 x 50 + 7 x 200 = 2600
        ->where('summary.value', '2600.00')
        ->where('products.data.0.on_hand', 17)
        ->where('products.data.0.avg_cost', '141.1765')
        ->where('products.data.0.breakdown', [['code' => 'AAA', 'quantity' => 10], ['code' => 'BBB', 'quantity' => 7]]));
});

it('switching to a single branch shows only that branch', function () {
    $this->actingAs($this->s->owner)->post(route('branch.switch'), ['branch_id' => $this->s->b->id]);

    $this->get(route('inventory.stocks.index'))->assertInertia(fn (Assert $page) => $page
        ->where('scope.branch', 'Bravo')->where('summary.units', 7)->where('products.data.0.on_hand', 7));
});

it('blocks stock screens for roles without the permissions', function () {
    // Inventory Staff can see everything but is not an all-branch user.
    $this->actingAs($this->s->inventoryA)->get(route('inventory.stocks.index'))->assertOk();

    foreach ([$this->s->cashierA, $this->s->technicianA] as $user) {
        $this->actingAs($user)->get(route('inventory.movements.index'))->assertForbidden();
        $this->actingAs($user)->get(route('inventory.valuation.index'))->assertForbidden();
    }
    auth()->logout();
    $this->get(route('inventory.stocks.index'))->assertRedirect(route('login'));
});

it('lists the movement history for the current branch with filters', function () {
    ($this->stock)($this->battery, $this->s->a, 6, '60.00');
    $this->service->move($this->s->managerA, $this->s->a, $this->screen, MovementType::Damaged, -2, $this->s->a, notes: 'Dropped');

    $this->actingAs($this->s->managerA)->get(route('inventory.movements.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('inventory/Movements')
            ->where('movements.total', 4)               // screen in, battery in, battery in, screen damaged
            ->where('movements.data.0.type.value', 'damaged')
            ->where('movements.data.0.quantity', -2)->where('movements.data.0.balance_after', 8)
            ->where('movements.data.0.unit_cost', '100.0000')->where('movements.data.0.total_cost', '-200.00')
            ->where('movements.data.0.notes', 'Dropped')->where('movements.data.0.by', $this->s->managerA->name)
            ->where('movements.data.0.reference', 'Branch #'.$this->s->a->id));

    $this->get(route('inventory.movements.index', ['type' => 'damaged']))->assertInertia(fn (Assert $page) => $page->where('movements.total', 1));
    $this->get(route('inventory.movements.index', ['product' => $this->battery->id]))->assertInertia(fn (Assert $page) => $page
        ->where('movements.total', 2)->where('product.name', 'iPhone 11 battery'));
    $this->get(route('inventory.movements.index', ['search' => 'galaxy']))->assertInertia(fn (Assert $page) => $page->where('movements.total', 2));
    $this->get(route('inventory.movements.index', ['from' => now()->addDay()->toDateString()]))->assertInertia(fn (Assert $page) => $page->where('movements.total', 0));
    $this->get(route('inventory.movements.index', ['from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()]))->assertInertia(fn (Assert $page) => $page->where('movements.total', 4));
});

it('never shows another branch its movements, and rejects bad filters', function () {
    $this->actingAs($this->s->managerB)->get(route('inventory.movements.index'))->assertInertia(fn (Assert $page) => $page
        ->where('movements.total', 1)->where('movements.data.0.branch', 'BBB'));

    $this->get(route('inventory.movements.index', ['type' => 'nonsense']))->assertSessionHasErrors('type');
    $this->get(route('inventory.movements.index', ['from' => '2026-02-01', 'to' => '2026-01-01']))->assertSessionHasErrors('to');

    expect(InventoryMovement::withoutGlobalScopes()->count())->toBe(3);
});

it('reports valuation by category, and by branch for all-branch users', function () {
    $this->actingAs($this->s->managerA)->get(route('inventory.valuation.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('inventory/Valuation')
            ->where('total.units', 14)->where('total.value', '1200.00')
            ->where('byCategory.0.name', 'Batteries')->where('byCategory.0.value', '200.00')
            ->where('byCategory.1.name', 'Screens')->where('byCategory.1.value', '1000.00')
            ->where('byBranch', []));

    $this->actingAs($this->s->owner)->post(route('branch.switch'), ['branch_id' => null]);
    $this->get(route('inventory.valuation.index'))->assertInertia(fn (Assert $page) => $page
        ->where('total.value', '2600.00')->where('scope.consolidated', true)
        ->where('byBranch.0.name', 'Alpha (AAA)')->where('byBranch.0.value', '1200.00')
        ->where('byBranch.1.name', 'Bravo (BBB)')->where('byBranch.1.value', '1400.00'));

    $this->actingAs($this->s->inventoryA)->get(route('inventory.valuation.index'))->assertOk();
});

it('flags negative stock rows on the valuation screen', function () {
    app(SettingsService::class)->updateBranch($this->s->a, ['allow_negative_stock' => true]);
    $this->service->move($this->s->managerA, $this->s->a, $this->cable, MovementType::Sale, -1, $this->s->a, allowNegative: true);

    $this->actingAs($this->s->managerA)->get(route('inventory.valuation.index'))->assertInertia(fn (Assert $page) => $page->where('negativeStockRows', 1));
});

it('gives inventory.history to the intended roles only', function () {
    foreach (['managerA', 'inventoryA', 'owner', 'superAdmin'] as $who) {
        expect($this->s->$who->can('inventory.history'))->toBeTrue($who);
    }
    expect($this->s->cashierA->can('inventory.history'))->toBeFalse()
        ->and($this->s->technicianA->can('inventory.history'))->toBeFalse();
});
