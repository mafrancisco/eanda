<?php

use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Services\InventoryService;
use App\Services\SettingsService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->s = scenario();
    $this->service = app(InventoryService::class);
    $this->product = Product::factory()->create(['organization_id' => $this->s->organization->id, 'name' => 'iPhone 11 screen']);
    // Any saved model can be the "document" for these tests. A branch is the simplest one.
    $this->doc = $this->s->a;

    $this->receive = fn (int $qty, string $cost, ?Branch $branch = null, $actor = null) => $this->service->move(
        $actor ?? $this->s->managerA, $branch ?? $this->s->a, $this->product, MovementType::PurchaseReceipt, $qty, $this->doc, $cost,
    );
    $this->take = fn (int $qty, $actor = null, bool $negative = false, MovementType $type = MovementType::Sale) => $this->service->move(
        $actor ?? $this->s->managerA, $this->s->a, $this->product, $type, -$qty, $this->doc, allowNegative: $negative,
    );
    $this->stock = fn (?Branch $branch = null) => InventoryStock::withoutGlobalScopes()->where('branch_id', ($branch ?? $this->s->a)->id)->where('product_id', $this->product->id)->first();
});

it('receives stock and writes a ledger line that names its document', function () {
    $movement = ($this->receive)(10, '100.00');

    expect($movement->quantity)->toBe(10)
        ->and($movement->balance_after)->toBe(10)
        ->and($movement->movement_type)->toBe(MovementType::PurchaseReceipt)
        ->and($movement->unit_cost)->toBe('100.0000')
        ->and($movement->total_cost)->toBe('1000.00')
        ->and($movement->reference_type)->toBe(Branch::class)
        ->and($movement->reference_id)->toBe($this->doc->id)
        ->and($movement->created_by)->toBe($this->s->managerA->id)
        ->and(($this->stock)()->quantity_on_hand)->toBe(10)
        ->and((string) ($this->stock)()->average_cost)->toBe('100.0000');
});

it('keeps a moving weighted average cost and leaves stock at that cost', function () {
    ($this->receive)(10, '100.00');
    ($this->receive)(10, '200.00');
    expect((string) ($this->stock)()->average_cost)->toBe('150.0000');

    $out = ($this->take)(5);
    expect($out->unit_cost)->toBe('150.0000')
        ->and($out->total_cost)->toBe('-750.00')
        ->and($out->balance_after)->toBe(15)
        ->and((string) ($this->stock)()->average_cost)->toBe('150.0000');

    ($this->receive)(5, '110.00');
    // (15 x 150 + 5 x 110) / 20 = 140
    expect((string) ($this->stock)()->average_cost)->toBe('140.0000');
});

it('rounds the average to four decimals, half up', function () {
    ($this->receive)(3, '10.00');
    ($this->receive)(4, '11.00');

    // (30 + 44) / 7 = 10.571428...
    expect((string) ($this->stock)()->average_cost)->toBe('10.5714');
});

it('restarts the average from the new cost when nothing was on hand', function () {
    ($this->receive)(2, '500.00');
    ($this->take)(2);
    ($this->receive)(4, '80.00');

    expect((string) ($this->stock)()->average_cost)->toBe('80.0000');
});

it('blocks stock from going below zero and changes nothing', function () {
    ($this->receive)(2, '100.00');

    expect(fn () => ($this->take)(3))->toThrow(InsufficientStockException::class, 'iPhone 11 screen');

    expect(($this->stock)()->quantity_on_hand)->toBe(2)
        ->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(1);
});

it('allows negative stock only with the request, the permission and the branch setting together', function () {
    ($this->receive)(1, '100.00');

    // Asked for, user has the permission, branch setting is off.
    expect(fn () => ($this->take)(2, $this->s->managerA, true))->toThrow(InsufficientStockException::class);

    app(SettingsService::class)->updateBranch($this->s->a, ['allow_negative_stock' => true]);

    // Setting on, permission present, but the caller did not ask.
    expect(fn () => ($this->take)(2, $this->s->managerA, false))->toThrow(InsufficientStockException::class);
    // Setting on, asked for, but this user lacks inventory.allow-negative.
    expect(fn () => ($this->take)(2, $this->s->inventoryA, true))->toThrow(InsufficientStockException::class);

    $movement = ($this->take)(2, $this->s->managerA, true);
    expect($movement->balance_after)->toBe(-1)
        ->and(($this->stock)()->quantity_on_hand)->toBe(-1);
});

it('rejects movements that are malformed', function () {
    $receive = fn (array $o = []) => $this->service->move(...[
        'actor' => $this->s->managerA, 'branch' => $this->s->a, 'product' => $this->product, 'type' => MovementType::PurchaseReceipt,
        'quantity' => 1, 'reference' => $this->doc, 'unitCost' => '10.00', ...$o,
    ]);

    expect(fn () => $receive(['quantity' => 0]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $receive(['quantity' => -1]))->toThrow(InvalidArgumentException::class, 'positive')
        ->and(fn () => $receive(['type' => MovementType::Sale, 'quantity' => 1]))->toThrow(InvalidArgumentException::class, 'negative')
        ->and(fn () => $receive(['unitCost' => null]))->toThrow(InvalidArgumentException::class, 'unit cost')
        ->and(fn () => $receive(['unitCost' => '-1']))->toThrow(InvalidArgumentException::class, 'unit cost')
        ->and(fn () => $receive(['reference' => new Branch]))->toThrow(LogicException::class);

    $otherOrg = Product::factory()->create();
    expect(fn () => $receive(['product' => $otherOrg]))->toThrow(InvalidArgumentException::class, 'different organizations');
    expect(InventoryMovement::withoutGlobalScopes()->count())->toBe(0);
});

it('lets a stock count variance go either way', function () {
    ($this->receive)(5, '100.00');
    $gain = $this->service->move($this->s->managerA, $this->s->a, $this->product, MovementType::CountAdjustment, 2, $this->doc, '100.00');
    $loss = $this->service->move($this->s->managerA, $this->s->a, $this->product, MovementType::CountAdjustment, -3, $this->doc);

    expect($gain->balance_after)->toBe(7)->and($loss->balance_after)->toBe(4);
});

it('keeps each branch stock separate', function () {
    ($this->receive)(10, '100.00', $this->s->a);
    ($this->receive)(4, '300.00', $this->s->b);

    expect(($this->stock)($this->s->a)->quantity_on_hand)->toBe(10)
        ->and((string) ($this->stock)($this->s->b)->average_cost)->toBe('300.0000')
        ->and($this->service->onHand($this->s->b, $this->product))->toBe(4);
});

it('hides other branches stock from branch staff', function () {
    ($this->receive)(10, '100.00', $this->s->a);
    ($this->receive)(4, '300.00', $this->s->b);

    $this->actingAs($this->s->managerA);

    expect(InventoryStock::query()->pluck('branch_id')->all())->toBe([$this->s->a->id])
        ->and(InventoryMovement::query()->pluck('branch_id')->unique()->all())->toBe([$this->s->a->id]);
});

it('rolls back the stock change when the caller fails afterwards', function () {
    ($this->receive)(5, '100.00');

    try {
        DB::transaction(function () {
            ($this->take)(2);
            throw new RuntimeException('document save failed');
        });
    } catch (RuntimeException) {
    }

    expect(($this->stock)()->quantity_on_hand)->toBe(5)
        ->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(1);
});

it('never lets a ledger line be changed or deleted', function () {
    $movement = ($this->receive)(5, '100.00');

    expect(fn () => $movement->forceFill(['quantity' => 99])->save())->toThrow(LogicException::class)
        ->and(fn () => $movement->delete())->toThrow(LogicException::class);

    // The database refuses it too, even when the model is bypassed.
    expect(fn () => DB::table('inventory_movements')->where('id', $movement->id)->update(['quantity' => 99]))->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::table('inventory_movements')->where('id', $movement->id)->delete())->toThrow(QueryException::class, 'append-only');
});

it('reconciles a clean ledger and reports tampering', function () {
    ($this->receive)(10, '100.00');
    ($this->receive)(5, '130.00');
    ($this->take)(4);

    $this->artisan('inventory:reconcile')->assertSuccessful();

    DB::table('inventory_stocks')->where('product_id', $this->product->id)->update(['quantity_on_hand' => 99]);
    $this->artisan('inventory:reconcile')->assertFailed();

    DB::table('inventory_stocks')->where('product_id', $this->product->id)->update(['quantity_on_hand' => 11, 'average_cost' => 1]);
    $this->artisan('inventory:reconcile')->assertFailed();
});

it('reports ledger lines that have no stock row', function () {
    ($this->receive)(3, '100.00');
    DB::table('inventory_stocks')->delete();

    $this->artisan('inventory:reconcile')->assertFailed();
});

it('gives the inventory permissions to the intended roles only', function () {
    $s = $this->s;
    foreach (['inventory.view', 'inventory.receive', 'inventory.adjust-approve', 'inventory.allow-negative', 'transfers.approve', 'purchase-orders.approve', 'supplier-payments.record'] as $p) {
        expect($s->managerA->can($p))->toBeTrue("manager {$p}")
            ->and($s->owner->can($p))->toBeTrue("owner {$p}")
            ->and($s->cashierA->can($p))->toBe($p === 'inventory.view', "cashier {$p}")
            ->and($s->technicianA->can($p))->toBe($p === 'inventory.view', "technician {$p}");
    }
    expect($s->inventoryA->can('inventory.receive'))->toBeTrue()
        ->and($s->inventoryA->can('inventory.adjust'))->toBeTrue()
        ->and($s->inventoryA->can('inventory.adjust-approve'))->toBeFalse()
        ->and($s->inventoryA->can('inventory.allow-negative'))->toBeFalse()
        ->and($s->inventoryA->can('suppliers.manage'))->toBeFalse()
        ->and($s->owner->can('suppliers.manage'))->toBeTrue()
        ->and($s->managerA->can('suppliers.manage'))->toBeFalse();
});

it('sets stock to a counted quantity and values what it finds', function () {
    ($this->receive)(10, '100.00');

    $down = $this->service->setOnHand($this->s->managerA, $this->s->a, $this->product, 7, $this->doc);
    expect($down['change'])->toBe(-3)->and($down['movement']->movement_type)->toBe(MovementType::CountAdjustment)
        ->and($down['movement']->unit_cost)->toBe('100.0000')->and(($this->stock)()->quantity_on_hand)->toBe(7);

    $up = $this->service->setOnHand($this->s->managerA, $this->s->a, $this->product, 12, $this->doc);
    expect($up['change'])->toBe(5)->and($up['movement']->unit_cost)->toBe('100.0000')->and((string) ($this->stock)()->average_cost)->toBe('100.0000');

    $same = $this->service->setOnHand($this->s->managerA, $this->s->a, $this->product, 12, $this->doc);
    expect($same)->toBe(['movement' => null, 'change' => 0])->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(3);
    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('values counted stock at the catalog cost when nothing was on hand, and rejects a negative count', function () {
    $this->product->update(['cost_price' => '42.50']);

    $found = $this->service->setOnHand($this->s->managerA, $this->s->a, $this->product, 4, $this->doc);
    expect($found['movement']->unit_cost)->toBe('42.5000')->and((string) ($this->stock)()->average_cost)->toBe('42.5000');

    expect(fn () => $this->service->setOnHand($this->s->managerA, $this->s->a, $this->product, -1, $this->doc))->toThrow(InvalidArgumentException::class);
});
