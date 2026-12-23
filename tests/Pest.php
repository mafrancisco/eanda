<?php

use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\TransactionService;
use App\Support\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
// Concurrency tests need committed data visible to child processes.
pest()->extend(TestCase::class)->use(DatabaseTruncation::class)->in('Concurrency');

/**
 * A seeded organization with two branches (A and B) and one user per role.
 * Owner and Super Admin are assigned to branch A only but can access all branches.
 *
 * @return object{organization: Organization, a: Branch, b: Branch, superAdmin: User, owner: User, managerA: User, managerB: User, cashierA: User, cashierB: User, technicianA: User, inventoryA: User}
 */
function scenario(): object
{
    (new RolesAndPermissionsSeeder)->run();

    $organization = Organization::factory()->create();
    $a = Branch::factory()->for($organization)->create(['code' => 'AAA', 'name' => 'Alpha']);
    $b = Branch::factory()->for($organization)->create(['code' => 'BBB', 'name' => 'Bravo']);

    $make = fn (Branch $branch, RoleName $role) => User::factory()->forBranch($branch, $role->value)->create();

    return (object) [
        'organization' => $organization,
        'a' => $a,
        'b' => $b,
        'superAdmin' => $make($a, RoleName::SuperAdmin),
        'owner' => $make($a, RoleName::Owner),
        'managerA' => $make($a, RoleName::BranchManager),
        'managerB' => $make($b, RoleName::BranchManager),
        'cashierA' => $make($a, RoleName::Cashier),
        'cashierB' => $make($b, RoleName::Cashier),
        'technicianA' => $make($a, RoleName::Technician),
        'inventoryA' => $make($a, RoleName::InventoryStaff),
    ];
}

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

/**
 * Rings up a sale the way the till does, opening the cashier's drawer first if needed.
 *
 * @param  list<array<string, mixed>>  $items
 */
function ringUp(User $cashier, Branch $branch, array $items, ?string $pay = null, ?int $customerId = null): Transaction
{
    Auth::guard()->setUser($cashier);
    $drawers = app(CashDrawerService::class);
    $drawers->openFor($cashier, $branch->id) ?? $drawers->open($cashier, $branch, '1000.00');

    $service = app(TransactionService::class);
    $cart = ['branch_id' => $branch->id, 'items' => $items, 'customer_id' => $customerId];
    $total = (string) $service->quote($cashier, $branch, $cart)['grand_total'];
    $cash = PaymentMethod::withoutGlobalScopes()->where('organization_id', $branch->organization_id)->where('code', 'cash')->firstOrFail();
    $cart['payments'] = [['payment_method_id' => $cash->id, 'amount' => $pay ?? $total, 'tendered' => $pay ?? $total]];

    $sale = $service->checkout($cashier, $branch, $cart);
    Auth::guard()->forgetUser();

    return $sale;
}

/** Every number a transaction keeps must agree with the rows behind it. */
function expectMoneyToAddUp(): void
{
    foreach (Transaction::withoutGlobalScopes()->get() as $t) {
        $paid = Money::of((string) DB::table('payments')->where('transaction_id', $t->id)->sum('amount'));
        $refunded = Money::of((string) DB::table('refunds')->where('transaction_id', $t->id)->sum('amount'));
        $returned = Money::of((string) DB::table('refund_items')->join('refunds', 'refunds.id', '=', 'refund_items.refund_id')->where('refunds.transaction_id', $t->id)->sum('refund_items.amount'));

        expect($t->amount_paid)->toBe((string) $paid, "{$t->transaction_number} amount_paid")
            ->and($t->refunded_total)->toBe((string) $refunded, "{$t->transaction_number} refunded_total")
            ->and($t->returned_total)->toBe((string) $returned, "{$t->transaction_number} returned_total")
            ->and(Money::of((string) $t->amount_paid)->compare((string) $t->refunded_total))->toBeGreaterThanOrEqual(0)
            ->and($t->balance)->toBe($t->status === 'voided' ? '0.00' : (string) $t->owing(), "{$t->transaction_number} balance");

        // Lines add up to the total, and the total to what the cashier was shown.
        if ($t->status !== 'open') {
            $lines = Money::of((string) DB::table('transaction_items')->where('transaction_id', $t->id)->sum('line_total'));
            expect((string) $lines)->toBe($t->grand_total, "{$t->transaction_number} lines");
        }
    }

    // A drawer holds exactly what its ledger says: cash in, less cash out.
    $service = app(CashDrawerService::class);
    foreach (CashDrawer::withoutGlobalScopes()->get() as $d) {
        $cashIn = Money::of((string) DB::table('payments')->where('cash_drawer_id', $d->id)->sum('amount'));
        $cashRefunds = Money::of((string) DB::table('refunds')->where('cash_drawer_id', $d->id)->sum('amount'));
        $cashExpenses = Money::of((string) DB::table('expenses')->where('cash_drawer_id', $d->id)->sum('amount'));
        $manual = Money::of((string) DB::table('cash_movements')->where('cash_drawer_id', $d->id)->whereIn('type', ['cash_in', 'adjustment'])->sum('amount'))
            ->sub((string) DB::table('cash_movements')->where('cash_drawer_id', $d->id)->where('type', 'cash_out')->sum('amount'));
        // A voided expense keeps its original cash-out line and adds an adjustment putting the money back.
        $expected = Money::of((string) $d->opening_balance)->add($cashIn)->sub($cashRefunds)->sub($cashExpenses)->add($manual);
        expect((string) $service->expected($d))->toBe((string) $expected, "drawer {$d->id}");
    }

    test()->artisan('inventory:reconcile')->assertSuccessful();
}
