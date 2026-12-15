<?php

use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function makeModel(int $organizationId, string $brand = 'Samsung', string $name = 'A12'): DeviceModel
{
    $brandModel = (new DeviceBrand(['name' => $brand]))->forceFill(['organization_id' => $organizationId]);
    $brandModel->save();

    return (new DeviceModel(['brand_id' => $brandModel->id, 'name' => $name]))->forceFill(['organization_id' => $organizationId]);
}

beforeEach(function () {
    $this->s = scenario();
    $this->category = ProductCategory::factory()->create(['organization_id' => $this->s->organization->id, 'name' => 'Screens']);
    $this->payload = fn (array $o = []) => [
        'sku' => 'scr-001', 'name' => 'Display A', 'category_id' => $this->category->id,
        'cost_price' => '500.00', 'selling_price' => '900.00', 'reorder_level' => 3, 'unit' => 'pc',
        'is_service_part' => true, 'is_active' => true, ...$o,
    ];
});

it('creates a product with uppercase SKU, compatibilities and cost', function () {
    $model = makeModel($this->s->organization->id);
    $model->save();

    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['compatible_model_ids' => [$model->id]]))
        ->assertRedirect(route('catalog.products.index'));

    $product = Product::firstOrFail();
    expect($product->sku)->toBe('SCR-001')
        ->and($product->cost_price)->toBe('500.00')
        ->and($product->organization_id)->toBe($this->s->organization->id)
        ->and($product->compatibleModels()->pluck('device_models.id')->all())->toBe([$model->id]);
});

it('suggests the next free SKU', function () {
    Product::factory()->create(['organization_id' => $this->s->organization->id, 'sku' => 'SKU-000007']);
    Product::factory()->create(['organization_id' => $this->s->organization->id, 'sku' => 'CUSTOM-1']);

    $this->actingAs($this->s->owner)->get(route('catalog.products.create'))
        ->assertInertia(fn (Assert $p) => $p->where('suggestedSku', 'SKU-000008'));
});

it('keeps SKU and barcode unique per organization', function () {
    Product::factory()->create(['organization_id' => $this->s->organization->id, 'sku' => 'SCR-001', 'barcode' => '4800001']);

    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['barcode' => '4800001']))
        ->assertSessionHasErrors(['sku', 'barcode']);

    // Another organization may reuse them.
    Product::factory()->create(['sku' => 'FREE-1', 'barcode' => '999']);
    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['sku' => 'FREE-1', 'barcode' => '999']))
        ->assertSessionHasNoErrors();
});

it('rejects categories and models from another organization', function () {
    $foreign = ProductCategory::factory()->create();
    $foreignModel = makeModel($foreign->organization_id, 'Foreign', 'X');
    $foreignModel->save();

    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['category_id' => $foreign->id]))
        ->assertSessionHasErrors('category_id');
    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['compatible_model_ids' => [$foreignModel->id]]))
        ->assertSessionHasErrors('compatible_model_ids.0');
});

it('validates prices and reorder level', function () {
    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['selling_price' => '-1', 'reorder_level' => -2, 'name' => '']))
        ->assertSessionHasErrors(['selling_price', 'reorder_level', 'name']);
    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['selling_price' => '10.555']))
        ->assertSessionHasErrors('selling_price');
});

it('hides cost from users without products.view-cost and never exposes it in props', function () {
    Product::factory()->create(['organization_id' => $this->s->organization->id, 'cost_price' => '321.00']);

    $this->actingAs($this->s->cashierA)->get(route('catalog.products.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('products.data.0.cost_price', null)->where('can.viewCost', false));

    $this->actingAs($this->s->managerA)->get(route('catalog.products.index'))
        ->assertInertia(fn (Assert $p) => $p->where('products.data.0.cost_price', '321.00'));
});

it('lets inventory staff manage products but not change the cost price', function () {
    $this->actingAs($this->s->inventoryA)->post(route('catalog.products.store'), ($this->payload)(['cost_price' => '999.00']))
        ->assertRedirect();
    $product = Product::firstOrFail();
    expect($product->cost_price)->toBe('0.00');

    $product->forceFill(['cost_price' => '120.00'])->save();
    $this->actingAs($this->s->inventoryA)->post(route('catalog.products.update', $product), ($this->payload)(['name' => 'Renamed', 'cost_price' => '1.00']))
        ->assertSessionHasNoErrors();
    expect($product->fresh()->name)->toBe('Renamed')->and($product->fresh()->cost_price)->toBe('120.00');

    $this->actingAs($this->s->owner)->post(route('catalog.products.update', $product), ($this->payload)(['cost_price' => '130.00']));
    expect($product->fresh()->cost_price)->toBe('130.00');
});

it('applies the role matrix to products', function () {
    $product = Product::factory()->create(['organization_id' => $this->s->organization->id]);

    foreach ([$this->s->cashierA, $this->s->technicianA, $this->s->managerA] as $user) {
        $this->actingAs($user)->get(route('catalog.products.index'))->assertOk();
        $this->actingAs($user)->get(route('catalog.products.create'))->assertForbidden();
        $this->actingAs($user)->post(route('catalog.products.store'), ($this->payload)())->assertForbidden();
        $this->actingAs($user)->patch(route('catalog.products.status', $product), ['is_active' => false])->assertForbidden();
    }
    expect(Product::count())->toBe(1);
});

it('stores a re-encoded image and removes it on request', function () {
    Storage::fake('public');

    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['image' => UploadedFile::fake()->image('p.jpg', 1600, 1200)]))
        ->assertSessionHasNoErrors();
    $product = Product::firstOrFail();
    Storage::disk('public')->assertExists($product->image_path);
    expect($product->image_path)->toEndWith('.png');

    $this->actingAs($this->s->owner)->post(route('catalog.products.update', $product), ($this->payload)(['remove_image' => true]));
    expect($product->fresh()->image_path)->toBeNull();

    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), ($this->payload)(['sku' => 'BAD-1', 'image' => UploadedFile::fake()->create('x.exe', 10)]))
        ->assertSessionHasErrors('image');
});

it('searches and filters products', function () {
    $orgId = $this->s->organization->id;
    Product::factory()->create(['organization_id' => $orgId, 'name' => 'Battery X', 'sku' => 'BAT-1', 'category_id' => $this->category->id, 'is_active' => false]);
    Product::factory()->create(['organization_id' => $orgId, 'name' => 'Case Y', 'sku' => 'CAS-1', 'barcode' => '12345']);

    $this->actingAs($this->s->owner)->get(route('catalog.products.index', ['search' => '12345']))
        ->assertInertia(fn (Assert $p) => $p->has('products.data', 1)->where('products.data.0.sku', 'CAS-1'));
    $this->actingAs($this->s->owner)->get(route('catalog.products.index', ['status' => 'inactive']))
        ->assertInertia(fn (Assert $p) => $p->has('products.data', 1)->where('products.data.0.sku', 'BAT-1'));
    $this->actingAs($this->s->owner)->get(route('catalog.products.index', ['category' => $this->category->id]))
        ->assertInertia(fn (Assert $p) => $p->has('products.data', 1));
});

it('deactivates products and returns 404 for foreign products', function () {
    $product = Product::factory()->create(['organization_id' => $this->s->organization->id]);
    $this->actingAs($this->s->owner)->patch(route('catalog.products.status', $product), ['is_active' => false]);
    expect($product->fresh()->is_active)->toBeFalse();

    $foreign = Product::factory()->create();
    $this->actingAs($this->s->owner)->get(route('catalog.products.edit', $foreign))->assertNotFound();
    $this->actingAs($this->s->owner)->post(route('catalog.products.update', $foreign), ($this->payload)())->assertNotFound();
});

it('audits price changes', function () {
    $product = Product::factory()->create(['organization_id' => $this->s->organization->id, 'selling_price' => '100.00']);
    $this->actingAs($this->s->owner)->post(route('catalog.products.update', $product), ($this->payload)(['sku' => $product->sku, 'selling_price' => '150.00']));

    $this->assertDatabaseHas('audit_logs', ['event' => 'product.updated', 'user_id' => $this->s->owner->id]);
});

it('manages product categories with a single parent level', function () {
    $owner = $this->s->owner;

    $this->actingAs($owner)->post(route('catalog.product-categories.store'), ['name' => 'Samsung Screens', 'parent_id' => $this->category->id, 'is_active' => true])
        ->assertSessionHasNoErrors();
    $child = ProductCategory::where('name', 'Samsung Screens')->firstOrFail();

    $this->actingAs($owner)->post(route('catalog.product-categories.store'), ['name' => 'Deep', 'parent_id' => $child->id])
        ->assertSessionHasErrors('parent_id');
    $this->actingAs($owner)->post(route('catalog.product-categories.store'), ['name' => 'Screens'])
        ->assertSessionHasErrors('name');
    $this->actingAs($owner)->put(route('catalog.product-categories.update', $this->category), ['name' => 'Screens', 'parent_id' => $this->category->id])
        ->assertSessionHasErrors('parent_id');
    $this->actingAs($owner)->put(route('catalog.product-categories.update', $this->category), ['name' => 'Screens', 'parent_id' => $child->id])
        ->assertSessionHasErrors('parent_id');

    $this->actingAs($owner)->put(route('catalog.product-categories.update', $child), ['name' => 'Samsung Screens', 'is_active' => false]);
    expect($child->fresh()->is_active)->toBeFalse();

    $this->actingAs($this->s->cashierA)->post(route('catalog.product-categories.store'), ['name' => 'Nope'])->assertForbidden();
});

it('manages device brands and models and blocks deleting used ones', function () {
    $owner = $this->s->owner;

    $this->actingAs($owner)->post(route('catalog.devices.brands.store'), ['name' => 'Apple'])->assertSessionHasNoErrors();
    $brand = DeviceBrand::firstOrFail();
    $this->actingAs($owner)->post(route('catalog.devices.brands.store'), ['name' => 'Apple'])->assertSessionHasErrors('name');

    $this->actingAs($owner)->post(route('catalog.devices.models.store'), ['brand_id' => $brand->id, 'name' => 'iPhone 13'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('catalog.devices.models.store'), ['brand_id' => $brand->id, 'name' => 'iPhone 13'])->assertSessionHasErrors('name');
    $model = DeviceModel::firstOrFail();

    $this->actingAs($owner)->delete(route('catalog.devices.brands.destroy', $brand))->assertSessionHasErrors('delete');

    Product::factory()->create(['organization_id' => $this->s->organization->id])->compatibleModels()->attach($model);
    $this->actingAs($owner)->delete(route('catalog.devices.models.destroy', $model))->assertSessionHasErrors('delete');

    DB::table('product_compatibilities')->delete();
    $this->actingAs($owner)->delete(route('catalog.devices.models.destroy', $model))->assertSessionHasNoErrors();
    $this->actingAs($owner)->delete(route('catalog.devices.brands.destroy', $brand))->assertSessionHasNoErrors();
    expect(DeviceBrand::count())->toBe(0);
});
