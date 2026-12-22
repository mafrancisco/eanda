<?php

use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Transaction;
use App\Models\TransactionVoid;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\PaymentService;
use App\Services\TransactionReversalService;
use App\Services\TransactionService;
use Illuminate\Validation\ValidationException;

// startParallel(), collectParallel() and runParallel() live in tests/Pest.php.

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->product = Product::factory()->create(['organization_id' => $this->org, 'selling_price' => '250.00']);
    $this->customer = Customer::factory()->create(['organization_id' => $this->org]);
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();
    $this->onHand = fn () => (int) InventoryStock::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->where('product_id', $this->product->id)->value('quantity_on_hand');
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $this->product, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');
});

it('never oversells when several tills ring up the same product at once', function () {
    $gcash = ($this->method)('gcash');

    // 4 processes x 4 attempts = 16 single-unit sales for 10 units.
    $code = sprintf(
        '$u = %1$s::find(%2$d); $b = %3$s::find(%4$d);'
        .'foreach (range(1, 4) as $i) { try { app(%5$s::class)->checkout($u, $b, ["items" => [["type" => "product", "id" => %6$d, "quantity" => 1]],'
        .' "payments" => [["payment_method_id" => %7$d, "amount" => "250.00", "reference_no" => "R-".$i]]]); echo "R:sold\n"; }'
        .' catch (%8$s) { echo "R:short\n"; } }',
        User::class, $this->s->cashierA->id, Branch::class, $this->s->a->id, TransactionService::class, $this->product->id, $gcash->id, ValidationException::class,
    );

    $results = array_count_values(runParallel(4, $code));

    expect($results['R:sold'])->toBe(10)->and($results['R:short'])->toBe(6)
        ->and(($this->onHand)())->toBe(0)
        ->and(Transaction::withoutGlobalScopes()->count())->toBe(10)
        // Numbers are unique and gapless even though ten tills raced for them.
        ->and(Transaction::withoutGlobalScopes()->pluck('transaction_number')->unique()->count())->toBe(10)
        ->and(DB::table('payments')->count())->toBe(10);

    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('never takes more than is owed when payments arrive together', function () {
    $this->actingAs($this->s->cashierA);
    $t = app(TransactionService::class)->checkout($this->s->cashierA, $this->s->a, [
        'customer_id' => $this->customer->id, 'items' => [['type' => 'product', 'id' => $this->product->id, 'quantity' => 4]], 'payments' => [],
    ]);
    expect($t->grand_total)->toBe('1000.00');

    // 1,000.00 owed. 4 processes x 2 attempts of 300.00 means three fit.
    $code = sprintf(
        '$u = %1$s::find(%2$d); $t = %3$s::withoutGlobalScopes()->find(%4$d); $m = %5$s::withoutGlobalScopes()->find(%6$d);'
        .'foreach (range(1, 2) as $i) { try { app(%7$s::class)->record($u, $t, $m, "300.00", null, "REF-".$i); echo "R:paid\n"; }'
        .' catch (%8$s) { echo "R:refused\n"; } }',
        User::class, $this->s->cashierA->id, Transaction::class, $t->id, PaymentMethod::class, ($this->method)('gcash')->id, PaymentService::class, ValidationException::class,
    );

    $results = array_count_values(runParallel(4, $code));

    expect($results['R:paid'])->toBe(3)->and($results['R:refused'])->toBe(5)
        ->and($t->fresh()->amount_paid)->toBe('900.00')->and($t->fresh()->balance)->toBe('100.00')
        ->and((string) DB::table('payments')->sum('amount'))->toBe('900.00');
});

it('opens only one drawer when the same cashier starts two at once', function () {
    $code = sprintf(
        '$u = %1$s::find(%2$d); $b = %3$s::find(%4$d);'
        .'try { app(%5$s::class)->open($u, $b, "100.00"); echo "R:opened\n"; } catch (%6$s) { echo "R:refused\n"; }',
        User::class, $this->s->cashierA->id, Branch::class, $this->s->a->id, CashDrawerService::class, ValidationException::class,
    );

    $results = array_count_values(runParallel(6, $code));

    expect($results['R:opened'])->toBe(1)->and($results['R:refused'])->toBe(5)
        ->and(CashDrawer::withoutGlobalScopes()->where('status', 'open')->count())->toBe(1)
        ->and(DB::table('cash_movements')->where('type', 'opening')->count())->toBe(1);
});

it('voids a sale only once when several people press the button together', function () {
    $drawer = app(CashDrawerService::class)->open($this->s->cashierA, $this->s->a, '500.00');
    $this->actingAs($this->s->cashierA);
    $t = app(TransactionService::class)->checkout($this->s->cashierA, $this->s->a, [
        'customer_id' => $this->customer->id, 'items' => [['type' => 'product', 'id' => $this->product->id, 'quantity' => 2]],
        'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '500.00']],
    ]);
    expect(($this->onHand)())->toBe(8);

    $code = sprintf(
        '$u = %1$s::find(%2$d); $t = %3$s::withoutGlobalScopes()->find(%4$d);'
        .'try { app(%5$s::class)->void($u, $t, "Customer changed their mind", "restock", ["username" => %6$s, "password" => "password"]); echo "R:voided\n"; }'
        .' catch (%7$s) { echo "R:refused\n"; }',
        User::class, $this->s->managerA->id, Transaction::class, $t->id, TransactionReversalService::class, var_export($this->s->managerA->username, true), ValidationException::class,
    );
    // The manager works the same drawer in every process, so the cash can come out of it.
    app(CashDrawerService::class)->close($this->s->cashierA, $drawer, '1000.00', null);
    app(CashDrawerService::class)->open($this->s->managerA, $this->s->a, '600.00');

    $results = array_count_values(runParallel(5, $code));

    expect($results['R:voided'])->toBe(1)->and($results['R:refused'])->toBe(4)
        ->and(TransactionVoid::withoutGlobalScopes()->count())->toBe(1)->and(Refund::withoutGlobalScopes()->count())->toBe(1)
        ->and($t->fresh()->status)->toBe('voided')->and(($this->onHand)())->toBe(10)
        ->and(DB::table('inventory_movements')->where('movement_type', 'return_in')->count())->toBe(1);

    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('returns each unit of a sale only once when refunds race', function () {
    $this->actingAs($this->s->cashierA);
    $t = app(TransactionService::class)->checkout($this->s->cashierA, $this->s->a, [
        'customer_id' => $this->customer->id, 'items' => [['type' => 'product', 'id' => $this->product->id, 'quantity' => 2]],
        'payments' => [['payment_method_id' => ($this->method)('gcash')->id, 'amount' => '500.00', 'reference_no' => 'GC-1']],
    ]);
    $item = $t->items->sole();

    // 2 units sold. 4 processes x 2 attempts to return one unit each: only two can succeed.
    $code = sprintf(
        '$u = %1$s::find(%2$d); $t = %3$s::withoutGlobalScopes()->find(%4$d);'
        .'foreach (range(1, 2) as $i) { try { app(%5$s::class)->refund($u, $t, [%6$d => ["quantity" => 1]], null, "Wrong part", ["username" => %7$s, "password" => "password"]); echo "R:refunded\n"; }'
        .' catch (%8$s) { echo "R:refused\n"; } }',
        User::class, $this->s->managerA->id, Transaction::class, $t->id, TransactionReversalService::class, $item->id, var_export($this->s->managerA->username, true), ValidationException::class,
    );

    $results = array_count_values(runParallel(4, $code));

    expect($results['R:refunded'])->toBe(2)->and($results['R:refused'])->toBe(6)
        ->and($t->fresh()->refunded_total)->toBe('500.00')->and($t->fresh()->returned_total)->toBe('500.00')->and(Refund::withoutGlobalScopes()->count())->toBe(2)
        ->and(($this->onHand)())->toBe(10);

    $this->artisan('inventory:reconcile')->assertSuccessful();
});
