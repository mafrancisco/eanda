<?php

use App\Enums\MovementType;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockCount;
use App\Models\User;
use App\Services\InventoryService;
use App\Support\NotificationItem;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->service = app(InventoryService::class);
    $org = $this->s->organization->id;
    $this->screens = ProductCategory::factory()->create(['organization_id' => $org, 'name' => 'Screens']);
    $this->parts = ProductCategory::factory()->create(['organization_id' => $org, 'name' => 'Parts']);
    $this->screen = Product::factory()->create(['organization_id' => $org, 'name' => 'Galaxy screen', 'sku' => 'SCR-1', 'category_id' => $this->screens->id, 'cost_price' => '90.00']);
    $this->battery = Product::factory()->create(['organization_id' => $org, 'name' => 'iPhone battery', 'sku' => 'BAT-1', 'category_id' => $this->parts->id, 'cost_price' => '40.00']);
    $this->cable = Product::factory()->create(['organization_id' => $org, 'name' => 'USB cable', 'sku' => 'CAB-1', 'category_id' => $this->parts->id, 'cost_price' => '5.00']);
    $this->retired = Product::factory()->create(['organization_id' => $org, 'name' => 'Old part', 'sku' => 'OLD-1', 'category_id' => $this->parts->id, 'is_active' => false]);

    $this->service->move($this->s->managerA, $this->s->a, $this->screen, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');
    $this->service->move($this->s->managerA, $this->s->a, $this->battery, MovementType::PurchaseReceipt, 5, $this->s->a, '50.00');
    $this->manager2 = User::factory()->forBranch($this->s->a, 'Branch Manager')->create();

    $this->open = fn ($user, array $o = []) => $this->actingAs($user)->post(route('inventory.counts.store'), ['branch_id' => $this->s->a->id, ...$o]);
    $this->count = fn () => StockCount::withoutGlobalScopes()->latest('id')->firstOrFail();
    $this->act = fn ($user, string $action, StockCount $c, array $data = []) => $this->actingAs($user)->post(route("inventory.counts.{$action}", $c), $data);
    $this->item = fn (StockCount $c, Product $p) => $c->items()->where('product_id', $p->id)->firstOrFail();
    $this->onHand = fn (Product $p) => (int) InventoryStock::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->where('product_id', $p->id)->value('quantity_on_hand');

    // Opens a count and starts counting.
    $this->begin = function ($user = null) {
        ($this->open)($user ?? $this->s->inventoryA);
        $c = ($this->count)();
        ($this->act)($user ?? $this->s->inventoryA, 'start', $c);

        return $c->fresh();
    };
    // Counts the given sku => quantity map and sends the count for review.
    $this->finish = function (StockCount $c, array $counted, $user = null) {
        $map = [];
        foreach ($counted as $sku => $qty) {
            $map[$c->items()->whereHas('product', fn ($q) => $q->where('sku', $sku))->firstOrFail()->id] = $qty;
        }
        ($this->act)($user ?? $this->s->inventoryA, 'submit', $c, ['counts' => $map])->assertSessionHasNoErrors();

        return $c->fresh();
    };
});

it('creates a draft count of the active products and of anything that still holds stock', function () {
    ($this->open)($this->s->inventoryA, ['notes' => 'Monthly count'])->assertRedirect()->assertSessionHasNoErrors();

    $c = ($this->count)();
    expect($c->count_number)->toMatch('/^AAA-SC-\d{6}-0001$/')->and($c->status)->toBe('draft')->and($c->started_by)->toBe($this->s->inventoryA->id)
        ->and($c->notes)->toBe('Monthly count')
        ->and($c->items()->count())->toBe(3)
        ->and(($this->item)($c, $this->screen)->system_quantity)->toBe(10)
        ->and((string) ($this->item)($c, $this->screen)->unit_cost)->toBe('100.0000')
        ->and(($this->item)($c, $this->cable)->system_quantity)->toBe(0)
        ->and((string) ($this->item)($c, $this->cable)->unit_cost)->toBe('5.0000');
    $this->assertDatabaseHas('audit_logs', ['event' => 'inventory.count_created', 'auditable_id' => $c->id]);
});

it('counts one category when asked, and refuses an empty scope', function () {
    ($this->open)($this->s->inventoryA, ['category_id' => $this->screens->id])->assertSessionHasNoErrors();
    expect(($this->count)()->items()->count())->toBe(1);

    $empty = ProductCategory::factory()->create(['organization_id' => $this->s->organization->id, 'name' => 'Empty']);
    ($this->act)($this->s->inventoryA, 'cancel', ($this->count)());
    ($this->open)($this->s->inventoryA, ['category_id' => $empty->id])->assertSessionHasErrors('category_id');
    ($this->open)($this->s->inventoryA, ['category_id' => 999999])->assertSessionHasErrors('category_id');
});

it('allows one open count per branch until it is finished or cancelled', function () {
    ($this->open)($this->s->inventoryA);
    ($this->open)($this->s->managerA)->assertSessionHasErrors('branch_id');
    expect(StockCount::withoutGlobalScopes()->count())->toBe(1);

    ($this->act)($this->s->inventoryA, 'cancel', ($this->count)(), ['note' => 'Wrong day'])->assertSessionHasNoErrors();
    expect(($this->count)()->status)->toBe('cancelled')->and(($this->count)()->review_note)->toBe('Wrong day');

    ($this->open)($this->s->managerA)->assertSessionHasNoErrors();
    expect(StockCount::withoutGlobalScopes()->count())->toBe(2);
});

it('checks permissions and branches for each step', function () {
    foreach ([$this->s->cashierA, $this->s->technicianA] as $user) {
        ($this->open)($user)->assertForbidden();
        $this->actingAs($user)->get(route('inventory.counts.create'))->assertForbidden();
        $this->actingAs($user)->get(route('inventory.counts.index'))->assertForbidden();
    }
    // Another branch's staff cannot count this branch.
    ($this->open)($this->s->managerB)->assertForbidden();
    expect(StockCount::withoutGlobalScopes()->count())->toBe(0);

    $c = ($this->begin)();
    $items = $c->items->pluck('id');
    // Inventory staff count, but a count is posted and sent back only by someone with inventory.count-post.
    ($this->act)($this->s->inventoryA, 'recount', $c, ['note' => 'x'])->assertForbidden();
    ($this->act)($this->s->inventoryA, 'post', $c)->assertForbidden();
    ($this->act)($this->s->managerB, 'save', $c, ['counts' => [$items[0] => 1]])->assertNotFound();
});

it('refreshes what the system expects when counting starts', function () {
    ($this->open)($this->s->inventoryA);
    $c = ($this->count)();
    expect(($this->item)($c, $this->screen)->system_quantity)->toBe(10);

    // A sale between creating the draft and starting.
    $this->service->move($this->s->managerA, $this->s->a, $this->screen, MovementType::Sale, -3, $this->s->a);
    ($this->act)($this->s->inventoryA, 'start', $c);

    expect($c->fresh()->status)->toBe('counting')->and(($this->item)($c, $this->screen)->system_quantity)->toBe(7);
    ($this->act)($this->s->inventoryA, 'start', $c)->assertSessionHasErrors('count');
});

it('keeps expected quantities from the people counting', function () {
    $c = ($this->begin)();

    $this->actingAs($this->s->inventoryA)->get(route('inventory.counts.show', $c))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/counts/Show')
            ->where('can.blind', true)->where('can.count', true)->where('can.review', false)
            ->where('count.items.0.system', null)->where('count.items.0.now', null));

    $this->actingAs($this->s->managerA)->get(route('inventory.counts.show', $c))
        ->assertInertia(fn (Assert $page) => $page->where('can.blind', false)->where('count.items.0.name', 'Galaxy screen')->where('count.items.0.system', 10));
});

it('saves counts as they go, treats empty as not counted, and rejects bad numbers', function () {
    $c = ($this->begin)();
    $screen = ($this->item)($c, $this->screen);
    $battery = ($this->item)($c, $this->battery);

    ($this->act)($this->s->inventoryA, 'save', $c, ['counts' => [$screen->id => 9, $battery->id => '']])->assertSessionHasNoErrors();
    expect($screen->fresh()->counted_quantity)->toBe(9)->and($battery->fresh()->counted_quantity)->toBeNull();

    ($this->act)($this->s->inventoryA, 'save', $c, ['counts' => [$screen->id => '']]);
    expect($screen->fresh()->counted_quantity)->toBeNull();

    ($this->act)($this->s->inventoryA, 'save', $c, ['counts' => [$screen->id => -1]])->assertSessionHasErrors('counts.'.$screen->id);
    ($this->act)($this->s->inventoryA, 'save', $c, ['counts' => [$screen->id => 'abc']])->assertSessionHasErrors('counts.'.$screen->id);
    ($this->act)($this->s->inventoryA, 'save', $c, ['counts' => [999999 => 1]])->assertSessionHasErrors('counts');
});

it('will not save counts before counting starts or after it is sent', function () {
    ($this->open)($this->s->inventoryA);
    $c = ($this->count)();
    $id = ($this->item)($c, $this->screen)->id;
    ($this->act)($this->s->inventoryA, 'save', $c, ['counts' => [$id => 1]])->assertSessionHasErrors('count');

    ($this->act)($this->s->inventoryA, 'start', $c);
    ($this->finish)($c, ['SCR-1' => 9]);
    ($this->act)($this->s->inventoryA, 'save', $c, ['counts' => [$id => 1]])->assertSessionHasErrors('count');
});

it('needs at least one counted product to send for review, then tells the reviewers', function () {
    $c = ($this->begin)();

    ($this->act)($this->s->inventoryA, 'submit', $c)->assertSessionHasErrors('counts');
    expect($c->fresh()->status)->toBe('counting');

    ($this->finish)($c, ['SCR-1' => 9]);
    $c->refresh();
    expect($c->status)->toBe('review')->and($c->submitted_by)->toBe($this->s->inventoryA->id)->and($c->submitted_at)->not->toBeNull();

    $kinds = fn (User $u) => DatabaseNotification::query()->where('notifiable_id', $u->id)->get()->pluck('data.kind')->all();
    expect($kinds($this->s->managerA))->toBe(['count.submitted'])->and($kinds($this->s->inventoryA))->toBe([]);
    $n = DatabaseNotification::query()->where('notifiable_id', $this->s->managerA->id)->firstOrFail();
    expect(NotificationItem::make($n)['url'])->toBe(route('inventory.counts.show', $c, false));
});

it('posts the count so stock equals what was counted, and leaves uncounted products alone', function () {
    $c = ($this->begin)();
    ($this->finish)($c, ['SCR-1' => 8, 'BAT-1' => 7]);   // screen 10 -> 8, battery 5 -> 7, cable not counted

    ($this->act)($this->s->managerA, 'post', $c)->assertSessionHasNoErrors();

    $c->refresh();
    expect($c->status)->toBe('posted')->and($c->posted_by)->toBe($this->s->managerA->id)
        ->and(($this->onHand)($this->screen))->toBe(8)->and(($this->onHand)($this->battery))->toBe(7)
        ->and(InventoryStock::withoutGlobalScopes()->where('product_id', $this->cable->id)->exists())->toBeFalse()
        ->and(($this->item)($c, $this->screen)->variance)->toBe(-2)->and(($this->item)($c, $this->battery)->variance)->toBe(2)
        ->and(($this->item)($c, $this->cable)->variance)->toBe(0);

    $loss = InventoryMovement::withoutGlobalScopes()->where('product_id', $this->screen->id)->where('movement_type', 'count_adjustment')->firstOrFail();
    $gain = InventoryMovement::withoutGlobalScopes()->where('product_id', $this->battery->id)->where('movement_type', 'count_adjustment')->firstOrFail();
    expect($loss->quantity)->toBe(-2)->and($loss->unit_cost)->toBe('100.0000')->and($loss->reference_type)->toBe(StockCount::class)->and($loss->reference_id)->toBe($c->id)
        ->and($gain->quantity)->toBe(2)->and($gain->unit_cost)->toBe('50.0000');

    $this->assertDatabaseHas('audit_logs', ['event' => 'inventory.count_posted', 'auditable_id' => $c->id, 'user_id' => $this->s->managerA->id]);
    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('applies the difference to the stock at the moment of posting', function () {
    $c = ($this->begin)();
    ($this->finish)($c, ['SCR-1' => 8]);

    // A sale after the count was sent: stock is 9 now. Setting it to the counted 8 removes one, not two.
    $this->service->move($this->s->managerA, $this->s->a, $this->screen, MovementType::Sale, -1, $this->s->a);
    ($this->act)($this->s->managerA, 'post', $c)->assertSessionHasNoErrors();

    expect(($this->onHand)($this->screen))->toBe(8)->and(($this->item)($c, $this->screen)->variance)->toBe(-1)
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'count_adjustment')->value('quantity'))->toBe(-1);
});

it('writes no movement for a product that matches, and can count a product down to zero', function () {
    $c = ($this->begin)();
    ($this->finish)($c, ['SCR-1' => 10, 'BAT-1' => 0]);
    ($this->act)($this->s->managerA, 'post', $c);

    expect(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'count_adjustment')->count())->toBe(1)
        ->and(($this->onHand)($this->screen))->toBe(10)->and(($this->onHand)($this->battery))->toBe(0);
});

it('values stock found on an empty shelf at the catalog cost', function () {
    $c = ($this->begin)();
    ($this->finish)($c, ['CAB-1' => 6]);
    ($this->act)($this->s->managerA, 'post', $c);

    $m = InventoryMovement::withoutGlobalScopes()->where('product_id', $this->cable->id)->firstOrFail();
    expect($m->quantity)->toBe(6)->and($m->unit_cost)->toBe('5.0000')->and(($this->onHand)($this->cable))->toBe(6);
});

it('does not let someone post a count they ran, except an all-branch owner', function () {
    $c = ($this->begin)($this->s->managerA);
    ($this->finish)($c, ['SCR-1' => 8], $this->s->managerA);

    ($this->act)($this->s->managerA, 'post', $c)->assertSessionHasErrors('count');
    expect($c->fresh()->status)->toBe('review')->and(($this->onHand)($this->screen))->toBe(10);

    ($this->act)($this->manager2, 'post', $c)->assertSessionHasNoErrors();
    expect($c->fresh()->status)->toBe('posted');

    // The submitter counts too: a different person started, but the one who sent it for review cannot post.
    $second = ($this->begin)($this->s->inventoryA);
    ($this->finish)($second, ['SCR-1' => 8], $this->manager2);
    ($this->act)($this->manager2, 'post', $second)->assertSessionHasErrors('count');
    ($this->act)($this->s->owner, 'post', $second)->assertSessionHasNoErrors();
});

it('cannot be posted twice or before it is in review', function () {
    $c = ($this->begin)();
    ($this->act)($this->s->managerA, 'post', $c)->assertSessionHasErrors('count');

    ($this->finish)($c, ['SCR-1' => 8]);
    ($this->act)($this->s->managerA, 'post', $c)->assertSessionHasNoErrors();
    ($this->act)($this->s->managerA, 'post', $c)->assertSessionHasErrors('count');
    ($this->act)($this->s->inventoryA, 'cancel', $c)->assertSessionHasErrors('count');

    expect(($this->onHand)($this->screen))->toBe(8);
});

it('sends a count back for a recount and keeps what was counted', function () {
    $c = ($this->begin)();
    ($this->finish)($c, ['SCR-1' => 3]);

    ($this->act)($this->s->managerA, 'recount', $c, ['note' => ''])->assertSessionHasErrors('note');
    ($this->act)($this->s->managerA, 'recount', $c, ['note' => 'Screens look too low'])->assertSessionHasNoErrors();

    $c->refresh();
    expect($c->status)->toBe('counting')->and($c->review_note)->toBe('Screens look too low')
        ->and(($this->item)($c, $this->screen)->counted_quantity)->toBe(3);

    ($this->finish)($c, ['SCR-1' => 10]);
    expect($c->fresh()->status)->toBe('review')->and($c->fresh()->review_note)->toBeNull();
});

it('flags products whose stock moved after counting began and shows what posting would change', function () {
    $c = ($this->begin)();
    ($this->finish)($c, ['SCR-1' => 8, 'BAT-1' => 5]);
    $this->service->move($this->s->managerA, $this->s->a, $this->screen, MovementType::Sale, -2, $this->s->a);

    $this->actingAs($this->s->managerA)->get(route('inventory.counts.show', $c))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('can.review', true)->where('can.own', false)
            ->where('count.items.0.sku', 'SCR-1')->where('count.items.0.moved', true)->where('count.items.0.now', 8)
            ->where('count.items.0.system', 10)->where('count.items.0.difference', 0)
            ->where('count.items.1.sku', 'BAT-1')->where('count.items.1.moved', false)->where('count.items.1.difference', 0)
            ->where('count.summary.counted', 2)->where('count.summary.lines', 3));
});

it('summarises the gains, losses and value before posting', function () {
    $c = ($this->begin)();
    ($this->finish)($c, ['SCR-1' => 8, 'BAT-1' => 7]);

    // -2 x 100.00 and +2 x 50.00
    $this->actingAs($this->s->managerA)->get(route('inventory.counts.show', $c))
        ->assertInertia(fn (Assert $page) => $page->where('count.summary.gain', 2)->where('count.summary.loss', 2)->where('count.summary.value', '-100.00'));

    ($this->act)($this->s->managerA, 'post', $c);
    $this->get(route('inventory.counts.show', $c))->assertInertia(fn (Assert $page) => $page
        ->where('count.status', 'posted')->where('count.items.0.difference', -2)->where('count.items.0.system', 10)->where('count.summary.value', '-100.00'));
});

it('keeps counts inside the branch', function () {
    ($this->open)($this->s->inventoryA);
    $c = ($this->count)();

    $this->actingAs($this->s->managerB)->get(route('inventory.counts.show', $c))->assertNotFound();
    $this->get(route('inventory.counts.index'))->assertInertia(fn (Assert $page) => $page->where('counts.total', 0));
    ($this->act)($this->s->managerB, 'cancel', $c)->assertNotFound();
});

it('lists open counts first and filters them', function () {
    ($this->open)($this->s->inventoryA);
    ($this->act)($this->s->inventoryA, 'cancel', ($this->count)());
    ($this->open)($this->s->inventoryA);

    $this->actingAs($this->s->managerA)->get(route('inventory.counts.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/counts/Index')
            ->where('counts.total', 2)->where('counts.data.0.status', 'draft')->where('counts.data.1.status', 'cancelled')->where('counts.data.0.products', 3));
    $this->get(route('inventory.counts.index', ['status' => 'cancelled']))->assertInertia(fn (Assert $page) => $page->where('counts.total', 1));
    $this->get(route('inventory.counts.index', ['status' => 'bogus']))->assertSessionHasErrors('status');
});
