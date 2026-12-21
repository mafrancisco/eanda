<?php

use App\Models\Product;
use App\Support\NotificationItem;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->product = fn (string $name, int $reorder = 5, array $o = []) => Product::factory()->create([
        'organization_id' => $this->org, 'name' => $name, 'reorder_level' => $reorder, ...$o,
    ]);
    // Puts a stock row at an exact quantity. The sweep only reads stock rows and products.
    $this->setStock = fn (Product $p, int $qty, $branch = null) => DB::table('inventory_stocks')->updateOrInsert(
        ['branch_id' => ($branch ?? $this->s->a)->id, 'product_id' => $p->id],
        ['organization_id' => $this->org, 'quantity_on_hand' => $qty, 'quantity_reserved' => 0, 'average_cost' => '10.0000', 'created_at' => now(), 'updated_at' => now()],
    );
    $this->sweep = fn () => $this->artisan('inventory:low-stock')->assertSuccessful();
    $this->alerts = fn ($user) => $user->fresh()->notifications()->where('data->kind', 'stock.low')->get();
});

it('tells the branch buyers once when stock falls to its reorder level', function () {
    $screen = ($this->product)('Galaxy screen', 5);
    ($this->setStock)($screen, 5);

    ($this->sweep)();

    $alert = ($this->alerts)($this->s->managerA)->sole();
    expect($alert->data['title'])->toBe('1 product needs reordering at '.$this->s->a->name)
        ->and($alert->data['body'])->toBe('Galaxy screen (5)')
        ->and(($this->alerts)($this->s->inventoryA))->toHaveCount(1)
        ->and(($this->alerts)($this->s->owner))->toHaveCount(1)
        // Staff who do not order stock, and other branches, hear nothing.
        ->and(($this->alerts)($this->s->cashierA))->toHaveCount(0)
        ->and(($this->alerts)($this->s->technicianA))->toHaveCount(0)
        ->and(($this->alerts)($this->s->managerB))->toHaveCount(0);
});

it('stays quiet above the reorder level and for products that are not watched', function () {
    ($this->setStock)(($this->product)('Plenty', 5), 6);
    ($this->setStock)(($this->product)('Unwatched', 0), 0);
    ($this->setStock)(($this->product)('Retired', 5, ['is_active' => false]), 1);

    ($this->sweep)();

    expect(($this->alerts)($this->s->managerA))->toHaveCount(0);
});

it('does not repeat the alert while the shortage lasts, and alerts again after a restock', function () {
    $screen = ($this->product)('Galaxy screen', 5);
    ($this->setStock)($screen, 4);
    ($this->sweep)();

    // Still short, and getting shorter: no second alert.
    ($this->setStock)($screen, 0);
    ($this->sweep)();
    expect(($this->alerts)($this->s->managerA))->toHaveCount(1);

    // Back above the level clears the mark, and falling again alerts again.
    ($this->setStock)($screen, 20);
    ($this->sweep)();
    ($this->setStock)($screen, 5);
    ($this->sweep)();
    expect(($this->alerts)($this->s->managerA))->toHaveCount(2);
});

it('sends one summary per branch and says how many more it left out', function () {
    foreach (range(1, 7) as $n) {
        ($this->setStock)(($this->product)("Part {$n}", 10), $n);
    }
    ($this->setStock)(($this->product)('Other branch part', 10), 1, $this->s->b);

    ($this->sweep)();

    $alert = ($this->alerts)($this->s->managerA)->sole();
    expect($alert->data['title'])->toBe('7 products need reordering at '.$this->s->a->name)
        // Lowest stock first, five names, then the rest as a count.
        ->and($alert->data['body'])->toBe('Part 1 (1), Part 2 (2), Part 3 (3), Part 4 (4), Part 5 (5) and 2 more')
        ->and(($this->alerts)($this->s->managerB)->sole()->data['body'])->toBe('Other branch part (1)');
});

it('respects a user who switched the alert off', function () {
    $this->actingAs($this->s->managerA)->put(route('notification-preferences.update'), ['preferences' => [['type' => 'stock.low', 'branch_id' => null, 'enabled' => false]]])->assertSessionHasNoErrors();
    ($this->setStock)(($this->product)('Galaxy screen', 5), 1);

    ($this->sweep)();

    expect(($this->alerts)($this->s->managerA))->toHaveCount(0)->and(($this->alerts)($this->s->inventoryA))->toHaveCount(1);
});

it('links the alert to the products that need reordering', function () {
    ($this->setStock)(($this->product)('Galaxy screen', 5), 0);
    ($this->setStock)(($this->product)('Plenty', 5), 50);
    ($this->setStock)(($this->product)('Unwatched', 0), 0);
    ($this->sweep)();

    $item = NotificationItem::make(($this->alerts)($this->s->managerA)->sole());
    expect($item['url'])->toBe('/inventory/stocks?status=reorder');

    // The screen the link opens lists exactly what the alert watches, out-of-stock items included.
    $this->actingAs($this->s->managerA)->get($item['url'])->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/Stocks')->has('products.data', 1)->where('products.data.0.name', 'Galaxy screen'));
});

it('is scheduled to run every five minutes', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('inventory:low-stock')->assertSuccessful();
});
