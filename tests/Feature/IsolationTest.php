<?php

/**
 * Phase 6 (task 6.4). Every route that takes a record is called with a record from another
 * organization, and every branch-scoped route with a record from a branch the user cannot access.
 * Each must answer 404 (or 403 where the role has no access at all). Every list page is also
 * checked for document numbers that belong to someone else. Records are made through the real
 * services, so they look exactly like the ones the screens create.
 */

use App\Actions\Repairs\AddRepairCharge;
use App\Actions\Repairs\RecordRepairPart;
use App\Enums\AdjustmentReason;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use App\Models\ExpenseCategory;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RepairJob;
use App\Models\RepairPhoto;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePackage;
use App\Models\Supplier;
use App\Models\User;
use App\Notifications\ReportReadyNotification;
use App\Services\CashDrawerService;
use App\Services\ExpenseService;
use App\Services\PurchaseOrderService;
use App\Services\StockAdjustmentService;
use App\Services\StockCountService;
use App\Services\StockReceivingService;
use App\Services\StockTransferService;
use App\Services\TransactionService;
use App\Services\WarrantyService;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/** Route parameters that are not records, with the value to use. */
const FIXED_PARAMETERS = [
    'format' => 'xlsx', 'group' => 'business', 'key' => 'daily-sales', 'size' => '80mm',
];

/** Routes left out, and why. */
const ISOLATION_SKIPPED = [
    'storage.local' => 'Laravel serves signed local files; no app records.',
    'storage.local.upload' => 'As above.',
    'brand.icon' => 'Public favicon of the signed-in user\'s own organization.',
    'pos.hardware.print' => 'A test printout with no records.',
    'admin.roles.update' => 'Roles are shared by every organization (Spatie Teams is off) and need roles.manage.',
    'admin.roles.destroy' => 'As above.',
    'admin.roles.edit' => 'As above.',
];

/** Parameters naming records that belong to the organization as a whole, not to one branch. */
const ORGANIZATION_WIDE = ['brand', 'model', 'category', 'customer', 'package', 'product', 'service', 'supplier'];

/**
 * One record of every kind in $main, made by people who work there. $second is the other end of a transfer.
 *
 * @return array<string, int|string>
 */
function recordsIn(Branch $main, Branch $second): array
{
    $org = $main->organization_id;
    $person = fn (string $role) => User::factory()->forBranch($main, $role)->create();
    $manager = $person(RoleName::BranchManager->value);
    $cashier = $person(RoleName::Cashier->value);
    $inventory = $person(RoleName::InventoryStaff->value);
    $technician = $person(RoleName::Technician->value);
    $manager->branches()->syncWithoutDetaching([$second->id]);
    $as = function (User $user) {
        Auth::guard()->setUser($user);

        return $user;
    };

    $product = Product::factory()->create(['organization_id' => $org, 'selling_price' => '250.00']);
    $supplier = Supplier::factory()->create(['organization_id' => $org]);

    $receipt = app(StockReceivingService::class)->receive($as($inventory), $main, ['reason' => 'Opening stock', 'items' => [['product_id' => $product->id, 'quantity' => 30, 'unit_cost' => '100.00']]]);
    $adjustment = app(StockAdjustmentService::class)->record($as($inventory), $main, AdjustmentReason::Damaged, [['product_id' => $product->id, 'quantity' => 1]], 'Dropped');
    $count = app(StockCountService::class)->create($as($manager), $main, null, null);
    $order = app(PurchaseOrderService::class)->create($as($manager), $main, ['supplier_id' => $supplier->id], [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => '90.00']]);
    $transfer = app(StockTransferService::class)->request($as($manager), $main, $second, [['product_id' => $product->id, 'quantity' => 2]], null);

    $drawer = app(CashDrawerService::class)->open($as($cashier), $main, '500.00');
    $cash = PaymentMethod::withoutGlobalScopes()->where('organization_id', $org)->where('code', 'cash')->firstOrFail();
    $sale = app(TransactionService::class)->checkout($cashier, $main, [
        'branch_id' => $main->id, 'items' => [['type' => 'product', 'id' => $product->id, 'quantity' => 1]],
        'payments' => [['payment_method_id' => $cash->id, 'amount' => '250.00', 'tendered' => '250.00']],
    ]);
    $expense = app(ExpenseService::class)->record($cashier, $main, [
        'expense_category_id' => ExpenseCategory::withoutGlobalScopes()->where('organization_id', $org)->value('id'),
        'amount' => '50.00', 'expense_date' => now()->toDateString(), 'payee' => 'Store', 'description' => null, 'payment_method_id' => $cash->id,
    ]);

    $service = Service::factory()->create(['organization_id' => $org]);
    $job = RepairJob::factory()->create(['branch_id' => $main->id, 'technician_id' => $technician->id, 'status_code' => 'in_progress']);
    $charge = app(AddRepairCharge::class)->handle($as($manager), $job, ['kind' => 'labor', 'service_id' => $service->id]);
    $part = app(RecordRepairPart::class)->handle($manager, $job, ['product_id' => $product->id, 'quantity' => 1]);
    $photo = (new RepairPhoto)->forceFill(['organization_id' => $org, 'branch_id' => $main->id, 'repair_job_id' => $job->id, 'path' => 'repairs/x.png', 'original_name' => 'x.png', 'mime' => 'image/png', 'size' => 1, 'stage' => 'intake', 'uploaded_by' => $manager->id]);
    $photo->save();
    $released = RepairJob::factory()->create(['branch_id' => $main->id, 'status_code' => 'released']);
    $warranty = app(WarrantyService::class)->issue($released, 30);

    $brand = (new DeviceBrand(['name' => 'Brand '.uniqid()]))->forceFill(['organization_id' => $org]);
    $brand->save();
    $model = (new DeviceModel(['brand_id' => $brand->id, 'name' => 'Model '.uniqid()]))->forceFill(['organization_id' => $org]);
    $model->save();

    $cashier->notify(new ReportReadyNotification('Daily sales', 'exports/'.$cashier->id.'/x.xlsx', 'x.xlsx'));
    $notification = $cashier->notifications()->firstOrFail()->id;
    Auth::guard()->forgetUser();

    return [
        'branch' => $main->id, 'user' => $cashier->id,
        'adjustment' => $adjustment->id, 'count' => $count->id, 'order' => $order->id, 'receipt' => $receipt->id, 'transfer' => $transfer->id,
        'drawer' => $drawer->id, 'transaction' => $sale->id, 'expense' => $expense->id,
        'repair' => $job->id, 'charge' => $charge->id, 'part' => $part->id, 'photo' => $photo->id, 'warranty' => $warranty->id,
        'customer' => Customer::factory()->create(['organization_id' => $org])->id, 'product' => $product->id, 'supplier' => $supplier->id,
        'service' => $service->id, 'package' => ServicePackage::factory()->create(['organization_id' => $org])->id,
        'product_category' => ProductCategory::factory()->create(['organization_id' => $org])->id,
        'service_category' => ServiceCategory::factory()->create(['organization_id' => $org])->id,
        'brand' => $brand->id, 'model' => $model->id,
        'notification' => $notification, 'id' => $notification,
        // Numbers that must never show up in someone else's lists.
        'numbers' => implode('|', [$receipt->receipt_number, $adjustment->adjustment_number, $count->count_number, $order->po_number,
            $transfer->transfer_number, $sale->transaction_number, $expense->expense_number, $job->tracking_number, $released->tracking_number]),
    ];
}

/** @return array<string, mixed> */
function isolationParams(RoutingRoute $route, array $records): array
{
    $params = [];
    foreach ($route->parameterNames() as $name) {
        $params[$name] = match (true) {
            array_key_exists($name, FIXED_PARAMETERS) => FIXED_PARAMETERS[$name],
            $name === 'document' => str_starts_with((string) $route->getName(), 'transactions.') ? 'receipt' : 'service-order',
            $name === 'category' => $records[str_contains((string) $route->getName(), 'product-categories') ? 'product_category' : 'service_category'],
            array_key_exists($name, $records) => $records[$name],
            default => throw new RuntimeException("No record for {{$name}} on {$route->getName()}. Add it to recordsIn()."),
        };
    }

    return $params;
}

/** @return list<RoutingRoute> Routes that take at least one record. */
function recordRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $r) => $r->getName() !== null && ! array_key_exists($r->getName(), ISOLATION_SKIPPED)
            && array_diff($r->parameterNames(), array_keys(FIXED_PARAMETERS)) !== [])
        ->values()->all();
}

function methodOf(RoutingRoute $route): string
{
    return collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->first();
}

beforeEach(function () {
    $this->s = scenario();
});

it('answers 404 on every record route for records of another organization', function () {
    $other = Organization::factory()->create();
    $records = recordsIn(Branch::factory()->for($other)->create(), Branch::factory()->for($other)->create());
    $routes = recordRoutes();
    expect(count($routes))->toBeGreaterThanOrEqual(90);

    $leaks = [];
    foreach ($routes as $route) {
        $status = $this->actingAs($this->s->superAdmin)->call(methodOf($route), route($route->getName(), isolationParams($route, $records)))->getStatusCode();
        if ($status !== 404) {
            $leaks[] = "{$route->getName()} answered {$status}";
        }
    }

    expect($leaks)->toBe([]);

    // Their own super administrator opens them.
    $theirs = User::factory()->forBranch(Branch::withoutGlobalScopes()->findOrFail($records['branch']), RoleName::SuperAdmin->value)->create();
    foreach (['transactions.show' => 'transaction', 'repairs.show' => 'repair', 'customers.show' => 'customer', 'suppliers.show' => 'supplier', 'catalog.products.edit' => 'product'] as $name => $key) {
        $this->actingAs($theirs)->get(route($name, $records[$key]))->assertOk();
    }
});

it('answers 404 or 403 on every branch route for records of a branch the user cannot access', function () {
    $c = Branch::factory()->for($this->s->organization)->create(['code' => 'CCC', 'name' => 'Charlie']);
    $records = recordsIn($this->s->b, $c);
    $routes = collect(recordRoutes())->reject(fn (RoutingRoute $r) => array_intersect($r->parameterNames(), ORGANIZATION_WIDE) !== []);
    expect($routes->count())->toBeGreaterThanOrEqual(67);

    $leaks = [];
    foreach ($routes as $route) {
        foreach ([$this->s->managerA, $this->s->cashierA, $this->s->inventoryA] as $user) {
            $status = $this->actingAs($user)->call(methodOf($route), route($route->getName(), isolationParams($route, $records)))->getStatusCode();
            if (! in_array($status, [403, 404], true)) {
                $leaks[] = "{$route->getName()} answered {$status} to {$user->getRoleNames()->first()}";
            }
        }
    }

    expect($leaks)->toBe([]);

    // The same records open for someone who works in branch B, so the 404s above are about access, not broken records.
    foreach (['transactions.show' => 'transaction', 'repairs.show' => 'repair', 'cash-drawers.show' => 'drawer', 'inventory.transfers.show' => 'transfer',
        'purchasing.orders.show' => 'order', 'inventory.adjustments.show' => 'adjustment', 'inventory.counts.show' => 'count', 'inventory.receiving.show' => 'receipt'] as $name => $key) {
        $this->actingAs($this->s->managerB)->get(route($name, $records[$key]))->assertOk();
    }
});

it('never lists another branch\'s or organization\'s documents', function () {
    $other = Organization::factory()->create();
    $foreign = recordsIn(Branch::factory()->for($other)->create(), Branch::factory()->for($other)->create());
    $branchB = recordsIn($this->s->b, Branch::factory()->for($this->s->organization)->create());
    $lists = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $r) => in_array('GET', $r->methods(), true) && $r->parameterNames() === [] && $r->getName() !== null
            && ! str_starts_with($r->uri(), '_') && collect($r->gatherMiddleware())->contains('auth'));
    expect($lists->count())->toBeGreaterThan(40);

    $seen = [];
    $check = function (User $user, string $numbers) use ($lists, &$seen) {
        foreach ($lists as $route) {
            $body = (string) $this->actingAs($user)->get(route($route->getName()))->getContent();
            foreach (explode('|', $numbers) as $number) {
                if (str_contains($body, $number)) {
                    $seen[] = "{$route->getName()} shows {$number} to {$user->getRoleNames()->first()}";
                }
            }
        }
    };

    // Control: branch B's own manager does see them on the transaction, repair and stock lists.
    $own = collect(['transactions.index', 'repairs.index', 'inventory.transfers.index'])->map(fn ($n) => (string) $this->actingAs($this->s->managerB)->get(route($n))->getContent())->implode(' ');
    expect(collect(explode('|', $branchB['numbers']))->filter(fn ($n) => str_contains($own, $n))->count())->toBeGreaterThanOrEqual(3);

    $check($this->s->superAdmin, $foreign['numbers']);
    $check($this->s->managerA, $branchB['numbers']);
    $check($this->s->cashierA, $branchB['numbers']);

    expect($seen)->toBe([]);
});
