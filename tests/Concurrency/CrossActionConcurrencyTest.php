<?php

/**
 * Phase 6 (task 6.5). Races between different kinds of action on the same drawer or the same stock.
 */

use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\InventoryStock;
use App\Models\InventoryTransfer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\StockTransferService;
use App\Services\TransactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->s = scenario();
    $this->product = Product::factory()->create(['organization_id' => $this->s->organization->id, 'selling_price' => '250.00']);
    app(InventoryService::class)->move($this->s->owner, $this->s->a, $this->product, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');
    $this->cash = PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->s->organization->id)->where('code', 'cash')->firstOrFail();
});

it('keeps the drawer ledger exact when it is closed while cash sales are posting', function () {
    $drawer = app(CashDrawerService::class)->open($this->s->cashierA, $this->s->a, '1000.00');

    $sell = sprintf(
        '$u = %1$s::find(%2$d); $b = %3$s::find(%4$d); auth()->setUser($u);'
        .'foreach (range(1, 3) as $i) { try { app(%5$s::class)->checkout($u, $b, ["items" => [["type" => "product", "id" => %6$d, "quantity" => 1]],'
        .' "payments" => [["payment_method_id" => %7$d, "amount" => "250.00", "tendered" => "250.00"]]]); echo "R:sold\n"; }'
        .' catch (%8$s) { echo "R:refused\n"; } usleep(20000); }',
        User::class, $this->s->cashierA->id, Branch::class, $this->s->a->id, TransactionService::class, $this->product->id, $this->cash->id, ValidationException::class,
    );
    $close = sprintf(
        '$u = %1$s::find(%2$d); auth()->setUser($u); usleep(30000); $s = app(%3$s::class); $d = %4$s::withoutGlobalScopes()->find(%5$d);'
        .'$s->close($u, $d, (string) $s->expected($d), "Counted during a rush"); echo "R:closed\n";',
        User::class, $this->s->cashierA->id, CashDrawerService::class, CashDrawer::class, $drawer->id,
    );

    $results = array_count_values(collectParallel([...startParallel(3, $sell), ...startParallel(1, $close)]));
    $closed = $drawer->fresh();

    // Every cash sale either went into the drawer before it closed or was refused for having no open drawer.
    expect($results['R:closed'])->toBe(1)
        ->and(($results['R:sold'] ?? 0) + ($results['R:refused'] ?? 0))->toBe(9)
        ->and($closed->status)->toBe(CashDrawer::CLOSED)
        ->and(DB::table('payments')->where('cash_drawer_id', $drawer->id)->count())->toBe($results['R:sold'] ?? 0)
        ->and(DB::table('cash_movements')->where('cash_drawer_id', $drawer->id)->where('created_at', '>', $closed->closed_at)->count())->toBe(0);
    $this->artisan('cash:reconcile-check')->assertSuccessful();
    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('never sends and sells the same unit when a transfer is released during sales', function () {
    $this->actingAs($this->s->managerA);
    $transfers = app(StockTransferService::class);
    $transfer = $transfers->request($this->s->managerA, $this->s->a, $this->s->b, [['product_id' => $this->product->id, 'quantity' => 6]], null);
    $transfers->approve($this->s->owner, $transfer);

    $sell = sprintf(
        '$u = %1$s::find(%2$d); $b = %3$s::find(%4$d); auth()->setUser($u);'
        .'foreach (range(1, 4) as $i) { try { app(%5$s::class)->checkout($u, $b, ["items" => [["type" => "product", "id" => %6$d, "quantity" => 1]],'
        .' "payments" => [["payment_method_id" => %7$d, "amount" => "250.00", "reference_no" => "G".$i]]]); echo "R:sold\n"; }'
        .' catch (%8$s) { echo "R:short\n"; } }',
        User::class, $this->s->cashierA->id, Branch::class, $this->s->a->id, TransactionService::class, $this->product->id,
        PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->s->organization->id)->where('code', 'gcash')->value('id'), ValidationException::class,
    );
    $release = sprintf(
        '$u = %1$s::find(%2$d); auth()->setUser($u); usleep(15000); try { app(%3$s::class)->release($u, %4$s::withoutGlobalScopes()->find(%5$d)); echo "R:sent\n"; }'
        .' catch (%6$s) { echo "R:not-sent\n"; }',
        User::class, $this->s->managerA->id, StockTransferService::class, InventoryTransfer::class, $transfer->id, ValidationException::class,
    );

    $results = array_count_values(collectParallel([...startParallel(3, $sell), ...startParallel(1, $release)]));
    $sent = (int) DB::table('inventory_transfer_items')->where('transfer_id', $transfer->id)->sum('quantity_released');
    $left = (int) InventoryStock::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->where('product_id', $this->product->id)->value('quantity_on_hand');

    // Ten units: what was sold plus what was sent plus what is left is exactly ten, and nothing went below zero.
    expect(($results['R:sold'] ?? 0) + $sent + $left)->toBe(10)
        ->and($left)->toBeGreaterThanOrEqual(0)
        ->and(($results['R:sent'] ?? 0) + ($results['R:not-sent'] ?? 0))->toBe(1);
    $this->artisan('inventory:reconcile')->assertSuccessful();
});
