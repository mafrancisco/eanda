<?php

use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePackage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->orgId = $this->s->organization->id;
    $this->payload = fn (array $o = []) => [
        'code' => 'scr-repl', 'name' => 'Screen replacement', 'standard_price' => '800.00',
        'estimated_minutes' => 60, 'warranty_days' => 30, 'is_active' => true, ...$o,
    ];
});

it('creates a service with an uppercase code and default technician', function () {
    $this->actingAs($this->s->owner)->post(route('catalog.services.store'), ($this->payload)(['default_technician_id' => $this->s->technicianA->id]))
        ->assertRedirect(route('catalog.services.index'));

    $service = Service::firstOrFail();
    expect($service->code)->toBe('SCR-REPL')
        ->and($service->standard_price)->toBe('800.00')
        ->and($service->default_technician_id)->toBe($this->s->technicianA->id);
});

it('validates service fields, unique code per organization and technician role', function () {
    Service::factory()->create(['organization_id' => $this->orgId, 'code' => 'SCR-REPL']);

    $this->actingAs($this->s->owner)->post(route('catalog.services.store'), ($this->payload)())->assertSessionHasErrors('code');
    $this->actingAs($this->s->owner)->post(route('catalog.services.store'), ($this->payload)(['code' => 'N1', 'standard_price' => 'abc', 'name' => '']))
        ->assertSessionHasErrors(['standard_price', 'name']);
    $this->actingAs($this->s->owner)->post(route('catalog.services.store'), ($this->payload)(['code' => 'N2', 'default_technician_id' => $this->s->cashierA->id]))
        ->assertSessionHasErrors('default_technician_id');

    Service::factory()->create(['code' => 'OTHER-1']);
    $this->actingAs($this->s->owner)->post(route('catalog.services.store'), ($this->payload)(['code' => 'OTHER-1']))->assertSessionHasNoErrors();
});

it('updates and deactivates a service without touching old records', function () {
    $service = Service::factory()->create(['organization_id' => $this->orgId, 'standard_price' => '100.00']);

    $this->actingAs($this->s->owner)->put(route('catalog.services.update', $service), ($this->payload)(['code' => $service->code, 'standard_price' => '150.00']));
    expect($service->fresh()->standard_price)->toBe('150.00');

    $this->actingAs($this->s->owner)->patch(route('catalog.services.status', $service), ['is_active' => false]);
    expect($service->fresh()->is_active)->toBeFalse();
    $this->assertDatabaseHas('audit_logs', ['event' => 'service.updated']);
});

it('applies the role matrix to services', function () {
    $service = Service::factory()->create(['organization_id' => $this->orgId]);

    foreach ([$this->s->cashierA, $this->s->technicianA, $this->s->managerA] as $user) {
        $this->actingAs($user)->get(route('catalog.services.index'))->assertOk();
        $this->actingAs($user)->get(route('catalog.packages.index'))->assertOk();
        $this->actingAs($user)->post(route('catalog.services.store'), ($this->payload)())->assertForbidden();
        $this->actingAs($user)->put(route('catalog.services.update', $service), ($this->payload)())->assertForbidden();
    }
    $this->actingAs($this->s->inventoryA)->get(route('catalog.services.index'))->assertForbidden();
});

it('searches and filters services', function () {
    $category = ServiceCategory::factory()->make(['name' => 'Screen']);
    $category->organization_id = $this->orgId;
    $category->save();
    Service::factory()->create(['organization_id' => $this->orgId, 'code' => 'AAA-1', 'name' => 'Battery swap']);
    Service::factory()->create(['organization_id' => $this->orgId, 'code' => 'BBB-1', 'name' => 'Screen fix', 'category_id' => $category->id, 'is_active' => false]);

    $this->actingAs($this->s->owner)->get(route('catalog.services.index', ['search' => 'bbb']))
        ->assertInertia(fn (Assert $p) => $p->has('services.data', 1)->where('services.data.0.code', 'BBB-1'));
    $this->actingAs($this->s->owner)->get(route('catalog.services.index', ['status' => 'active']))
        ->assertInertia(fn (Assert $p) => $p->has('services.data', 1)->where('services.data.0.code', 'AAA-1'));
    $this->actingAs($this->s->owner)->get(route('catalog.services.index', ['category' => $category->id]))
        ->assertInertia(fn (Assert $p) => $p->has('services.data', 1));
});

it('manages service categories with unique names', function () {
    $this->actingAs($this->s->owner)->post(route('catalog.service-categories.store'), ['name' => 'Software'])->assertSessionHasNoErrors();
    $this->actingAs($this->s->owner)->post(route('catalog.service-categories.store'), ['name' => 'Software'])->assertSessionHasErrors('name');

    $category = ServiceCategory::firstOrFail();
    $this->actingAs($this->s->owner)->put(route('catalog.service-categories.update', $category), ['name' => 'Software', 'is_active' => false])->assertSessionHasNoErrors();
    expect($category->fresh()->is_active)->toBeFalse();
    $this->actingAs($this->s->cashierA)->post(route('catalog.service-categories.store'), ['name' => 'X'])->assertForbidden();
});

it('returns 404 for services of another organization', function () {
    $foreign = Service::factory()->create();

    $this->actingAs($this->s->owner)->get(route('catalog.services.edit', $foreign))->assertNotFound();
    $this->actingAs($this->s->owner)->put(route('catalog.services.update', $foreign), ($this->payload)())->assertNotFound();
});

it('creates and updates a package with service and product items', function () {
    $service = Service::factory()->create(['organization_id' => $this->orgId]);
    $product = Product::factory()->create(['organization_id' => $this->orgId]);
    $payload = fn (array $o = []) => [
        'code' => 'pkg-1', 'name' => 'Screen combo', 'price' => '1200.00', 'is_active' => true,
        'items' => [['type' => 'service', 'id' => $service->id, 'quantity' => 1], ['type' => 'product', 'id' => $product->id, 'quantity' => 2]], ...$o,
    ];

    $this->actingAs($this->s->owner)->post(route('catalog.packages.store'), $payload())->assertRedirect(route('catalog.packages.index'));
    $package = ServicePackage::with('items')->firstOrFail();
    expect($package->code)->toBe('PKG-1')->and($package->items)->toHaveCount(2)
        ->and($package->items->firstWhere('product_id', $product->id)->quantity)->toBe(2);

    $this->actingAs($this->s->owner)->put(route('catalog.packages.update', $package), $payload(['items' => [['type' => 'service', 'id' => $service->id, 'quantity' => 3]]]));
    expect($package->fresh()->items)->toHaveCount(1)->and($package->fresh()->items->first()->quantity)->toBe(3);

    $this->actingAs($this->s->owner)->get(route('catalog.packages.edit', $package))
        ->assertInertia(fn (Assert $p) => $p->where('package.items.0.type', 'service')->where('package.items.0.id', $service->id));
});

it('rejects empty packages, foreign items and duplicate items', function () {
    $mine = Service::factory()->create(['organization_id' => $this->orgId]);
    $foreign = Service::factory()->create();
    $base = ['code' => 'P1', 'name' => 'P', 'price' => '10.00'];

    $this->actingAs($this->s->owner)->post(route('catalog.packages.store'), $base + ['items' => []])->assertSessionHasErrors('items');
    $this->actingAs($this->s->owner)->post(route('catalog.packages.store'), $base + ['items' => [['type' => 'service', 'id' => $foreign->id, 'quantity' => 1]]])
        ->assertSessionHasErrors('items.0.id');
    $this->actingAs($this->s->owner)->post(route('catalog.packages.store'), $base + ['items' => [
        ['type' => 'service', 'id' => $mine->id, 'quantity' => 1], ['type' => 'service', 'id' => $mine->id, 'quantity' => 1],
    ]])->assertSessionHasErrors('items.0.id');
    expect(ServicePackage::count())->toBe(0);
});

it('deactivates packages and keeps them per organization', function () {
    $package = ServicePackage::factory()->create(['organization_id' => $this->orgId]);

    $this->actingAs($this->s->owner)->patch(route('catalog.packages.status', $package), ['is_active' => false]);
    expect($package->fresh()->is_active)->toBeFalse();
    $this->actingAs($this->s->cashierA)->patch(route('catalog.packages.status', $package), ['is_active' => true])->assertForbidden();
});
