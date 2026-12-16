<?php

use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\InventoryTransfer;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\StockTransferService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

/** Starts `$processes` copies of the same PHP snippet. */
function startParallel(int $processes, string $code): array
{
    $running = [];
    for ($i = 0; $i < $processes; $i++) {
        $p = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code], base_path(), [
            'APP_ENV' => 'testing',
            'DB_DATABASE' => config('database.connections.mysql.database'),
            'CACHE_STORE' => 'array',
        ]);
        $p->start();
        $running[] = $p;
    }

    return $running;
}

/** Waits for the processes and returns every output line that starts with "R:". */
function collectParallel(array $running): array
{
    $lines = [];
    foreach ($running as $p) {
        $p->wait();
        expect($p->getExitCode())->toBe(0, $p->getErrorOutput().$p->getOutput());
        $lines = array_merge($lines, array_values(array_filter(array_map('trim', explode("\n", $p->getOutput())), fn ($l) => str_starts_with($l, 'R:'))));
    }

    return $lines;
}

/** Starts `$processes` copies of the same PHP snippet and returns each one's output lines. */
function runParallel(int $processes, string $code): array
{
    return collectParallel(startParallel($processes, $code));
}

beforeEach(function () {
    $this->organization = Organization::factory()->create(['timezone' => 'UTC']);
    $this->branch = Branch::factory()->for($this->organization)->create(['code' => 'INV']);
    $this->user = User::factory()->create(['organization_id' => $this->organization->id]);
    $this->product = Product::factory()->create(['organization_id' => $this->organization->id]);
});

it('never oversells when many processes take the same stock at once', function () {
    app(InventoryService::class)->move($this->user, $this->branch, $this->product, MovementType::PurchaseReceipt, 20, $this->branch, '50.00');

    // 6 processes x 5 attempts = 30 attempts for 20 units.
    $code = sprintf(
        '$s = app(%1$s::class); $u = %2$s::find(%3$d); $b = %4$s::find(%5$d); $p = %6$s::find(%7$d);'
        .'foreach (range(1, 5) as $i) { try { $s->move($u, $b, $p, %8$s::Sale, -1, $b); echo "R:ok\n"; }'
        .' catch (%9$s) { echo "R:short\n"; } }',
        InventoryService::class, User::class, $this->user->id, Branch::class, $this->branch->id,
        Product::class, $this->product->id, MovementType::class, InsufficientStockException::class,
    );

    $results = array_count_values(runParallel(6, $code));

    expect($results['R:ok'])->toBe(20)
        ->and($results['R:short'])->toBe(10);

    $stock = InventoryStock::withoutGlobalScopes()->where('branch_id', $this->branch->id)->first();
    expect($stock->quantity_on_hand)->toBe(0);

    // The ledger shows 20 in, 20 out, and balances that step down one at a time.
    $balances = InventoryMovement::withoutGlobalScopes()->where('movement_type', 'sale')->orderBy('id')->pluck('balance_after')->all();
    expect($balances)->toBe(range(19, 0));

    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('creates one stock row and the right totals when first receipts race', function () {
    // Nothing exists yet for this product in this branch: every process tries to create the row.
    $code = sprintf(
        '$s = app(%1$s::class); $u = %2$s::find(%3$d); $b = %4$s::find(%5$d); $p = %6$s::find(%7$d);'
        .'foreach (range(1, 4) as $i) { $s->move($u, $b, $p, %8$s::PurchaseReceipt, 2, $b, "10.00"); echo "R:in\n"; }',
        InventoryService::class, User::class, $this->user->id, Branch::class, $this->branch->id,
        Product::class, $this->product->id, MovementType::class,
    );

    $results = runParallel(6, $code);

    expect($results)->toHaveCount(24);

    $stocks = InventoryStock::withoutGlobalScopes()->where('branch_id', $this->branch->id)->where('product_id', $this->product->id)->get();
    expect($stocks)->toHaveCount(1)
        ->and($stocks->first()->quantity_on_hand)->toBe(48)
        ->and((string) $stocks->first()->average_cost)->toBe('10.0000')
        ->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(24);

    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('sends a transfer only once when several people release it at the same moment', function () {
    $s = scenario();
    $product = Product::factory()->create(['organization_id' => $s->organization->id]);
    $service = app(InventoryService::class);
    $service->move($s->managerA, $s->a, $product, MovementType::PurchaseReceipt, 10, $s->a, '100.00');

    $transfers = app(StockTransferService::class);
    $transfers->request($s->managerB, $s->a, $s->b, [['product_id' => $product->id, 'quantity' => 4]], null);
    $transfer = InventoryTransfer::withoutGlobalScopes()->firstOrFail();
    $transfers->approve($s->managerA, $transfer);

    $code = sprintf(
        '$t = %1$s::withoutGlobalScopes()->find(%2$d); $u = %3$s::find(%4$d);'
        .'foreach (range(1, 2) as $i) { try { app(%5$s::class)->release($u, $t); echo "R:sent\n"; }'
        .' catch (%6$s) { echo "R:refused\n"; } }',
        InventoryTransfer::class, $transfer->id, User::class, $s->inventoryA->id, StockTransferService::class, ValidationException::class,
    );

    $results = array_count_values(runParallel(5, $code));

    // Ten attempts, one winner. The rest see that it already moved on.
    expect($results['R:sent'])->toBe(1)->and($results['R:refused'])->toBe(9);

    $stock = InventoryStock::withoutGlobalScopes()->where('branch_id', $s->a->id)->where('product_id', $product->id)->first();
    expect($stock->quantity_on_hand)->toBe(6)
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'transfer_out')->count())->toBe(1)
        ->and($transfer->fresh()->status)->toBe('in_transit');

    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('keeps the ledger exact when stock counts are applied while sales are happening', function () {
    $service = app(InventoryService::class);
    $service->move($this->user, $this->branch, $this->product, MovementType::PurchaseReceipt, 40, $this->branch, '10.00');

    $sell = sprintf(
        '$s = app(%1$s::class); $u = %2$s::find(%3$d); $b = %4$s::find(%5$d); $p = %6$s::find(%7$d);'
        .'foreach (range(1, 8) as $i) { try { $s->move($u, $b, $p, %8$s::Sale, -1, $b); echo "R:sold\n"; } catch (%9$s) { echo "R:short\n"; } }',
        InventoryService::class, User::class, $this->user->id, Branch::class, $this->branch->id,
        Product::class, $this->product->id, MovementType::class, InsufficientStockException::class,
    );
    $count = sprintf(
        '$s = app(%1$s::class); $u = %2$s::find(%3$d); $b = %4$s::find(%5$d); $p = %6$s::find(%7$d);'
        .'foreach ([25, 30, 12] as $target) { $s->setOnHand($u, $b, $p, $target, $b); echo "R:counted\n"; }',
        InventoryService::class, User::class, $this->user->id, Branch::class, $this->branch->id, Product::class, $this->product->id,
    );

    $results = array_count_values(collectParallel([...startParallel(4, $sell), ...startParallel(2, $count)]));

    expect($results['R:counted'])->toBe(6);

    // Whatever order they ran in, the stock row must equal the sum of the ledger and never go negative.
    $stock = InventoryStock::withoutGlobalScopes()->where('branch_id', $this->branch->id)->first();
    $ledger = (int) InventoryMovement::withoutGlobalScopes()->where('branch_id', $this->branch->id)->sum('quantity');
    expect($stock->quantity_on_hand)->toBe($ledger)->and($stock->quantity_on_hand)->toBeGreaterThanOrEqual(0);

    $this->artisan('inventory:reconcile')->assertSuccessful();
});
