<?php

use App\Enums\RepairStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeviceBrand;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\RepairStatusHistory;
use App\Models\RepairWarranty;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\User;
use App\Services\BranchContext;
use App\Services\WarrantyService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

it('seeds a complete, consistent demo shop through the real actions', function () {
    $this->seed(DatabaseSeeder::class);

    // The clock is back to normal and nothing is dated in the future.
    expect(Carbon::hasTestNow())->toBeFalse();
    expect(RepairJob::withoutGlobalScopes()->max('received_at'))->toBeLessThanOrEqual(now()->toDateTimeString());
    expect(RepairStatusHistory::withoutGlobalScopes()->max('created_at'))->toBeLessThanOrEqual(now()->toDateTimeString());

    // Catalog.
    expect(DeviceBrand::withoutGlobalScopes()->count())->toBe(8)
        ->and(Product::withoutGlobalScopes()->count())->toBe(24)
        ->and(Service::withoutGlobalScopes()->count())->toBe(12)
        ->and(ServicePackage::withoutGlobalScopes()->count())->toBe(2)
        ->and(Customer::withoutGlobalScopes()->count())->toBe(40);

    $jobs = RepairJob::withoutGlobalScopes()->with('customer')->get();
    $byStatus = $jobs->groupBy('status_code')->map->count();

    // 36 planned jobs plus the warranty claim, with every status present.
    expect($jobs)->toHaveCount(37)
        ->and($byStatus->keys()->sort()->values()->all())->toBe(collect(RepairStatus::cases())->map->value->sort()->values()->all())
        ->and($byStatus['unrepairable'])->toBe(2)->and($byStatus['cancelled'])->toBe(3)->and($byStatus['released'])->toBe(9);
    expect($jobs->pluck('branch_id')->unique())->toHaveCount(Branch::withoutGlobalScopes()->count());

    // Status history matches the job, in order, starting at the received time.
    foreach ($jobs as $job) {
        $history = RepairStatusHistory::withoutGlobalScopes()->where('repair_job_id', $job->id)->orderBy('id')->get();
        expect($history->last()->new_status)->toBe($job->status_code)
            ->and($history->first()->previous_status)->toBeNull()
            ->and($history->pluck('created_at')->map->getTimestamp()->all())->toBe($history->pluck('created_at')->map->getTimestamp()->sort()->values()->all());
        foreach ($history->skip(1)->values() as $i => $row) {
            expect($row->previous_status)->toBe($history[$i]->new_status);
        }
    }

    // Closed jobs: no passcode, nothing owing. Released jobs have a release time.
    foreach ($jobs->whereIn('status_code', ['released', 'cancelled']) as $job) {
        expect($job->device_passcode)->toBeNull();
    }
    foreach ($jobs->where('status_code', 'released') as $job) {
        expect($job->balance)->toBe('0.00')->and($job->released_at)->not->toBeNull();
    }
    expect($jobs->whereNotIn('status_code', ['released', 'cancelled'])->filter(fn ($j) => $j->device_passcode !== null))->not->toBeEmpty();
    expect($jobs->filter(fn ($j) => bccomp((string) $j->balance, '0', 2) < 0))->toBeEmpty();

    // Job numbers are unique and well formed.
    expect($jobs->pluck('tracking_number')->unique())->toHaveCount(37)
        ->and($jobs->pluck('tracking_number')->every(fn ($n) => preg_match('/^[A-Z]+-RJ-\d{6}-\d{4}$/', $n) === 1))->toBeTrue();

    // Warranty variety: covered, expired, voided, none, and a claim.
    $service = app(WarrantyService::class);
    $today = now()->toDateString();
    $states = RepairWarranty::withoutGlobalScopes()->get()->map(fn ($w) => $service->state($w, $today)['state'])->countBy();
    expect($states['covered'] ?? 0)->toBeGreaterThanOrEqual(3)->and($states['expired'] ?? 0)->toBeGreaterThanOrEqual(2)->and($states['voided'] ?? 0)->toBe(1);
    expect(RepairWarranty::withoutGlobalScopes()->count())->toBe(8); // 9 released, one has a zero-day service.

    $claim = $jobs->whereNotNull('original_repair_job_id');
    expect($claim)->toHaveCount(1)->and($claim->first()->estimated_cost)->toBe('0.00')->and($claim->first()->status_code)->toBe('for_diagnosis')
        ->and($jobs->firstWhere('id', $claim->first()->original_repair_job_id)->status_code)->toBe('released');

    // Scenarios worth demonstrating.
    $open = $jobs->whereNotIn('status_code', ['released', 'cancelled', 'unrepairable']);
    expect($open->filter(fn ($j) => $j->estimated_completion_at !== null && $j->estimated_completion_at->toDateString() < $today))->toHaveCount(1)
        ->and($jobs->filter(fn (RepairJob $j) => $j->needsReapproval()))->toHaveCount(1)
        ->and($jobs->where('priority', 'urgent')->count())->toBeGreaterThanOrEqual(3);

    // Everything went through the audited actions, and the chain is intact.
    expect(DB::table('audit_logs')->where('event', 'repair_job.status_changed')->count())->toBeGreaterThan(80)
        ->and(DB::table('audit_logs')->where('event', 'warranty.voided')->count())->toBe(1)
        ->and(DatabaseNotification::count())->toBeGreaterThan(50);
    $this->artisan('audit:verify')->assertSuccessful();

    // Repeat customers exist.
    expect($jobs->groupBy('customer_id')->filter(fn ($g) => $g->count() >= 2))->not->toBeEmpty();

    // Three months of counter trade, purchasing and cash, all through the services.
    $sales = DB::table('transactions')->where('type', '!=', 'repair');
    expect((clone $sales)->count())->toBeGreaterThan(1000)
        ->and(Carbon::parse((clone $sales)->min('transacted_at'))->lessThan(now()->subDays(85)))->toBeTrue()
        ->and((clone $sales)->where('status', 'voided')->count())->toBeGreaterThan(10)
        ->and(DB::table('refunds')->count())->toBeGreaterThan(10)
        ->and(DB::table('expenses')->pluck('expense_category_id')->unique()->count())->toBeGreaterThanOrEqual(4)
        ->and(DB::table('inventory_transfers')->where('status', 'received')->count())->toBeGreaterThan(5)
        ->and(DB::table('supplier_payments')->count())->toBeGreaterThan(20);

    // Payments add up on every sale, and some customers still owe.
    $mismatched = DB::table('transactions as t')
        ->leftJoinSub(DB::table('payments')->where('status', 'posted')->groupBy('transaction_id')->selectRaw('transaction_id, SUM(amount) AS paid'), 'p', 'p.transaction_id', '=', 't.id')
        ->where('t.status', '!=', 'voided')->whereRaw('COALESCE(p.paid, 0) <> t.amount_paid')->count();
    expect($mismatched)->toBe(0)
        ->and((clone $sales)->where('status', 'completed')->whereColumn('amount_paid', '<', 'grand_total')->count())->toBeGreaterThan(0);

    // Purchasing shows every stage: paid, still owed, and on order.
    $orders = DB::table('purchase_orders')->get();
    expect($orders->where('payment_status', 'paid')->count())->toBeGreaterThan(20)
        ->and($orders->where('status', 'received')->where('payment_status', 'unpaid')->count())->toBeGreaterThan(0)
        ->and($orders->where('status', 'ordered')->count())->toBeGreaterThan(0);

    // Every drawer before today is closed and reviewed, except the latest ones before the morning review. Stock never went below zero.
    expect(DB::table('cash_drawers')->where('status', 'closed')->count())->toBeBetween(1, 3)
        ->and(DB::table('cash_drawers')->where('status', 'open')->where('opened_at', '<', now()->startOfDay()->subHours(8))->count())->toBe(0)
        ->and(DB::table('inventory_stocks')->where('quantity_on_hand', '<', 0)->count())->toBe(0)
        ->and(DB::table('inventory_stocks')->where('quantity_on_hand', 0)->count())->toBeGreaterThan(0);
    $this->artisan('inventory:reconcile')->assertSuccessful();

    // Phase 6 (6.6): inventory accuracy beyond the replay in inventory:reconcile.
    // Every movement points at a document that exists.
    foreach (DB::table('inventory_movements')->distinct()->pluck('reference_type') as $type) {
        $table = (new $type)->getTable();
        $missing = DB::table('inventory_movements as m')->where('m.reference_type', $type)
            ->leftJoin("{$table} as r", 'r.id', '=', 'm.reference_id')->whereNull('r.id')->count();
        expect($missing)->toBe(0, "movements pointing at missing {$type} rows");
    }
    // A stock row is worth what its ledger says, within a cent per movement of rounding.
    $values = DB::table('inventory_stocks as s')
        ->joinSub(DB::table('inventory_movements')->groupBy('branch_id', 'product_id')->selectRaw('branch_id, product_id, SUM(total_cost) AS cost, COUNT(*) AS n'), 'm', fn ($j) => $j->on('m.branch_id', '=', 's.branch_id')->on('m.product_id', '=', 's.product_id'))
        ->get(['s.quantity_on_hand', 's.average_cost', 'm.cost', 'm.n']);
    expect($values)->not->toBeEmpty();
    foreach ($values as $v) {
        $diff = abs((float) bcsub(bcmul((string) $v->quantity_on_hand, (string) $v->average_cost, 4), (string) $v->cost, 4));
        expect($diff)->toBeLessThanOrEqual(0.01 * $v->n + 0.01);
    }
    // Each sold line took exactly its quantity out of stock, at the cost the ledger recorded.
    $lines = DB::table('transaction_items as i')->join('inventory_movements as m', 'm.id', '=', 'i.inventory_movement_id')
        ->where(fn ($q) => $q->whereRaw('m.quantity <> -i.quantity')->orWhereRaw('m.unit_cost <> i.unit_cost'))->count();
    expect($lines)->toBe(0)->and(DB::table('transaction_items')->whereNotNull('inventory_movement_id')->count())->toBeGreaterThan(1000);

    // Phase 6 (6.2): every money record agrees on three months of trading.
    $this->artisan('cash:reconcile-check')->assertSuccessful();
    expectMoneyToAddUp();

    // Phase 5 exit criterion: on the seeded shop, every dashboard card equals the report it links to.
    $owner = User::query()->where('username', 'owner')->firstOrFail();
    $today = now('Asia/Manila')->toDateString();
    $range = ['from' => now('Asia/Manila')->subDays(60)->toDateString(), 'to' => $today];
    $month = ['from' => now('Asia/Manila')->startOfMonth()->toDateString(), 'to' => $today];
    $this->withSession([BranchContext::SESSION_KEY => 'all'])->actingAs($owner);
    $props = fn (string $route, array $query) => $this->get(route($route, $query))->assertOk()->viewData('page')['props'];
    $cards = collect($props('dashboard', $range)['kpis'])->pluck('value', 'key');
    $report = fn (string $key, array $query = []) => $props('reports.show', [$key, ...($query ?: $range)]);

    expect($cards['sales_month'])->toBe($report('daily-sales', $month)['totals']['sales'])
        ->and($cards['outstanding'])->toBe($report('outstanding-balances')['totals']['balance'])
        ->and($cards['inventory_value'])->toBe($report('valuation')['totals']['value'])
        ->and($cards['low_stock'])->toBe($report('low-stock')['rows']['total'])
        ->and($cards['pending_repairs'])->toBe($report('repairs-pending')['rows']['total'])
        ->and($cards['completed_repairs'])->toBe($report('repairs-completed')['rows']['total'])
        ->and(bccomp((string) $cards['sales_month'], '0', 2))->toBe(1)
        ->and(bccomp((string) $cards['outstanding'], '0', 2))->toBe(1);
});

it('opens every page without a server error, as every role, on the seeded shop', function () {
    // Phase 6 (6.1). Every GET route, with records from Manila where the route takes one.
    $this->seed(DatabaseSeeder::class);
    $branch = Branch::query()->where('code', 'MNL')->firstOrFail();
    $first = fn (string $table, array $where = []) => DB::table($table)->where($where)->orderBy('id')->value('id');
    $records = [
        'branch' => $branch->id, 'repair' => $first('repair_jobs', ['branch_id' => $branch->id]), 'transaction' => $first('transactions', ['branch_id' => $branch->id]),
        'drawer' => $first('cash_drawers', ['branch_id' => $branch->id]), 'expense' => $first('expenses', ['branch_id' => $branch->id]),
        'order' => $first('purchase_orders', ['branch_id' => $branch->id]), 'receipt' => $first('purchase_receipts', ['branch_id' => $branch->id]),
        'transfer' => $first('inventory_transfers'), 'warranty' => $first('repair_warranties', ['branch_id' => $branch->id]),
        'customer' => $first('customers'), 'product' => $first('products'), 'service' => $first('services'), 'supplier' => $first('suppliers'),
        'package' => $first('service_packages'), 'user' => $first('users'), 'role' => $first('roles'),
        'document' => 'service-order', 'group' => 'business', 'key' => 'daily-sales', 'format' => 'xlsx', 'size' => '80mm',
    ];
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => in_array('GET', $r->methods(), true)
        && $r->getName() !== null && ! str_starts_with($r->uri(), '_') && ! in_array($r->getName(), ['logout', 'storage.local'], true)
        && array_diff($r->parameterNames(), array_keys($records)) === [] && collect($r->gatherMiddleware())->contains('auth'));
    expect($routes->count())->toBeGreaterThan(70);

    $errors = [];
    foreach (['superadmin', 'owner', 'manager.mnl', 'cashier.mnl', 'tech.mnl', 'inventory.mnl'] as $username) {
        $user = User::query()->where('username', $username)->firstOrFail();
        foreach ($routes as $route) {
            $params = collect($route->parameterNames())->mapWithKeys(fn ($p) => [$p => $route->getName() === 'transactions.print' && $p === 'document' ? 'receipt' : $records[$p]])->all();
            $status = $this->actingAs($user)->get(route($route->getName(), $params))->getStatusCode();
            if ($status >= 500) {
                $errors[] = "{$route->getName()} answered {$status} to {$username}";
            }
        }
    }

    expect($errors)->toBe([]);
});
