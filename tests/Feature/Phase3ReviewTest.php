<?php

/**
 * Phase 3 review (task 3.15). These tests enumerate routes, statuses and roles
 * rather than picking examples, so a new route or status that skips a rule fails here.
 */

use App\Enums\RepairStatus;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RepairDiagnosis;
use App\Models\RepairJob;
use App\Models\RepairPhoto;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePackage;
use App\Services\WarrantyService;
use App\Support\Permissions;
use App\Support\RepairWorkflow;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/** Phase 3 routes that take a record, keyed by route name. */
function phase3RecordRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $r) => $r->getName() !== null
            && preg_match('/^(customers|catalog|repairs|warranties)\./', $r->getName()) === 1
            && $r->parameterNames() !== [])
        ->mapWithKeys(fn (RoutingRoute $r) => [$r->getName() => $r])
        ->all();
}

function routeMethod(RoutingRoute $route): string
{
    return collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->first();
}

/** Builds the parameters for a route from a set of records, failing loudly on an unknown parameter. */
function routeParams(RoutingRoute $route, array $records): array
{
    $params = [];

    foreach ($route->parameterNames() as $name) {
        $key = $name === 'category'
            ? (str_contains($route->getName(), 'product-categories') ? 'product_category' : 'service_category')
            : $name;

        if (! array_key_exists($key, $records)) {
            throw new RuntimeException("No test record for parameter {{$name}} of route {$route->getName()}. Add one to the Phase 3 review.");
        }
        $params[$name] = $records[$key];
    }

    return $params;
}

/** One record of every kind owned by the given organization and branch. */
function phase3Records(int $organizationId, int $branchId): array
{
    $make = function (string $class, array $attrs) use ($organizationId) {
        $model = (new $class($attrs))->forceFill(['organization_id' => $organizationId]);
        $model->save();

        return $model;
    };

    $brand = $make(DeviceBrand::class, ['name' => 'Brand '.uniqid()]);
    $model = $make(DeviceModel::class, ['brand_id' => $brand->id, 'name' => 'Model '.uniqid()]);
    $job = RepairJob::factory()->create(['branch_id' => $branchId, 'device_passcode' => '1234']);
    $warranty = app(WarrantyService::class)->issue($job, 30);

    return [
        'customer' => Customer::factory()->create(['organization_id' => $organizationId])->id,
        'product' => Product::factory()->create(['organization_id' => $organizationId])->id,
        'product_category' => ProductCategory::factory()->create(['organization_id' => $organizationId])->id,
        'service' => Service::factory()->create(['organization_id' => $organizationId])->id,
        'service_category' => ServiceCategory::factory()->create(['organization_id' => $organizationId])->id,
        'package' => ServicePackage::factory()->create(['organization_id' => $organizationId])->id,
        'brand' => $brand->id,
        'model' => $model->id,
        'repair' => $job->id,
        'warranty' => $warranty->id,
        'charge' => 1,
        'part' => 1,
        'photo' => 1,
        'document' => 'service-order',
    ];
}

beforeEach(function () {
    $this->s = scenario();
});

// Login

it('requires login on every route except the public ones', function () {
    $public = ['home', 'login', 'login.store', 'logout', 'password.request', 'password.email', 'password.reset', 'password.update',
        'two-factor.login', 'two-factor.login.store', 'storage.local', 'storage.local.upload', 'up',
        // The favicon: only the logo the sign-in page already shows.
        'brand.icon'];

    $unprotected = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $r) => ! in_array($r->getName(), $public, true)
            && ! str_starts_with($r->uri(), '_')
            && ! str_starts_with($r->uri(), 'sanctum/')
            && $r->uri() !== 'up' // Laravel health check
            && collect($r->gatherMiddleware())->doesntContain(fn ($m) => $m === 'auth' || str_starts_with($m, 'auth:') || $m === 'guest'))
        ->map(fn (RoutingRoute $r) => implode('|', $r->methods()).' '.$r->uri().' ('.($r->getName() ?? 'unnamed').')')
        ->values()->all();

    expect($unprotected)->toBe([]);
});

it('sends signed-out visitors to the login page from every Phase 3 route', function () {
    $records = phase3Records($this->s->organization->id, $this->s->a->id);

    foreach (phase3RecordRoutes() as $name => $route) {
        $response = $this->call(routeMethod($route), route($name, routeParams($route, $records)));
        expect($response->getStatusCode())->toBe(302, "{$name} answered {$response->getStatusCode()} to a signed-out visitor")
            ->and($response->headers->get('Location'))->toEndWith('/login');
    }
});

// Isolation

it('returns 404 on every Phase 3 record route for records of another organization', function () {
    $other = Organization::factory()->create();
    $otherBranch = Branch::factory()->for($other)->create();
    $records = phase3Records($other->id, $otherBranch->id);

    expect(phase3RecordRoutes())->not->toBeEmpty();

    foreach (phase3RecordRoutes() as $name => $route) {
        $response = $this->actingAs($this->s->superAdmin)->call(routeMethod($route), route($name, routeParams($route, $records)));
        expect($response->getStatusCode())->toBe(404, "{$name} answered {$response->getStatusCode()} for another organization's record");
    }
});

it('returns 404 on every repair and warranty route for records of a branch the user cannot access', function () {
    $records = phase3Records($this->s->organization->id, $this->s->b->id);
    $branchRoutes = collect(phase3RecordRoutes())->filter(fn ($r, $name) => preg_match('/^(repairs|warranties)\./', $name) === 1);

    expect($branchRoutes)->not->toBeEmpty();

    foreach ($branchRoutes as $name => $route) {
        $response = $this->actingAs($this->s->managerA)->call(routeMethod($route), route($name, routeParams($route, $records)));
        expect($response->getStatusCode())->toBe(404, "{$name} answered {$response->getStatusCode()} for a branch B record");
    }
});

it('refuses every repair, warranty, customer and service route to a role without access', function () {
    // Inventory Staff has catalog product rights only.
    $records = phase3Records($this->s->organization->id, $this->s->a->id);
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $r) => preg_match(
        '/^(repairs|warranties|customers|catalog\.(services|service-categories|packages))\./', (string) $r->getName(),
    ) === 1);

    expect($routes->count())->toBeGreaterThan(20);

    foreach ($routes as $route) {
        $response = $this->actingAs($this->s->inventoryA)->call(routeMethod($route), route($route->getName(), routeParams($route, $records)));
        expect($response->getStatusCode())->toBeIn([403, 404], "{$route->getName()} answered {$response->getStatusCode()} to Inventory Staff");
    }
    expect(RepairJob::query()->withoutGlobalScopes()->count())->toBe(1);
});

// Permissions match the documented matrix (docs/03-roles-permissions.md)

it('grants Phase 3 permissions exactly as the documented matrix says', function () {
    $phase3 = fn (array $list) => collect($list)->filter(fn ($p) => preg_match('/^(customers|repairs|warranties|products|services|prices)\./', $p) === 1)->sort()->values()->all();
    $sorted = fn (array $list) => collect($list)->sort()->values()->all();
    $defaults = Permissions::roleDefaults();

    $everything = $phase3(Permissions::all());

    expect($phase3($defaults[RoleName::SuperAdmin->value]))->toBe($everything)
        ->and($phase3($defaults[RoleName::Owner->value]))->toBe($everything)
        ->and($phase3($defaults[RoleName::BranchManager->value]))->toBe($sorted([
            'customers.view', 'customers.create', 'customers.update',
            'products.view', 'products.view-cost', 'services.view', 'prices.override',
            'repairs.view', 'repairs.view-all', 'repairs.create', 'repairs.update', 'repairs.assign', 'repairs.update-status',
            'repairs.cancel', 'repairs.cancel-started', 'repairs.release', 'repairs.override-balance',
            'repairs.diagnose', 'repairs.record-labor', 'repairs.custom-charges', 'repairs.approve-estimate',
            'repairs.view-device-credentials', 'repairs.print', 'warranties.lookup', 'warranties.manage',
        ]))
        ->and($phase3($defaults[RoleName::Cashier->value]))->toBe($sorted([
            'customers.view', 'customers.create', 'customers.update', 'products.view', 'services.view',
            'repairs.view', 'repairs.view-all', 'repairs.create', 'repairs.update', 'repairs.send-to-diagnosis', 'repairs.cancel',
            'repairs.release', 'repairs.approve-estimate', 'repairs.print', 'warranties.lookup',
        ]))
        ->and($phase3($defaults[RoleName::Technician->value]))->toBe($sorted([
            'customers.view', 'products.view', 'services.view',
            'repairs.view', 'repairs.update', 'repairs.work-status', 'repairs.diagnose', 'repairs.record-labor',
            'repairs.view-device-credentials', 'repairs.print', 'warranties.lookup',
        ]))
        ->and($phase3($defaults[RoleName::InventoryStaff->value]))->toBe($sorted(['products.view', 'products.manage', 'products.view-cost']));
});

it('keeps every default permission inside the catalog', function () {
    foreach (Permissions::roleDefaults() as $role => $permissions) {
        expect(array_diff($permissions, Permissions::all()))->toBe([], "{$role} has a permission that is not in the catalog");
    }
});

// Workflow

it('refuses every status change that is not in the transition map, even for the Super Admin', function () {
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id, 'balance' => '0.00']);
    $refused = 0;

    foreach (RepairStatus::cases() as $from) {
        foreach (RepairStatus::cases() as $to) {
            if ($from->canMoveTo($to)) {
                continue;
            }
            $job->forceFill(['status_code' => $from->value])->saveQuietly();

            $this->actingAs($this->s->superAdmin)->patch(route('repairs.status', $job), [
                'status' => $to->value, 'from' => $from->value, 'remarks' => 'test', 'confirm_name' => $job->customer->full_name,
            ])->assertSessionHasErrors('status');

            expect($job->fresh()->status_code)->toBe($from->value, "{$from->value} moved to {$to->value}");
            $refused++;
        }
    }

    // 10 statuses, 100 pairs, 17 allowed moves (10 forward plus 7 cancellations).
    expect($refused)->toBe(83);
});

it('allows every move in the map for the Super Admin when its preconditions are met', function () {
    $allowed = 0;

    foreach (RepairStatus::cases() as $from) {
        foreach ($from->next() as $to) {
            $job = RepairJob::factory()->create([
                'branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id,
                'status_code' => $from->value, 'balance' => '0.00',
            ]);
            (new RepairDiagnosis(['branch_id' => $job->branch_id, 'repair_job_id' => $job->id, 'technician_id' => $this->s->technicianA->id, 'diagnosis' => 'x']))
                ->forceFill(['organization_id' => $job->organization_id])->save();

            $this->actingAs($this->s->superAdmin)->patch(route('repairs.status', $job), [
                'status' => $to->value, 'from' => $from->value, 'remarks' => 'Reason given', 'confirm_name' => $job->customer->full_name,
            ])->assertSessionHasNoErrors();

            expect($job->fresh()->status_code)->toBe($to->value);
            $allowed++;
        }
    }

    expect($allowed)->toBe(17);
});

it('gives each role exactly the documented status moves', function () {
    // [role user, from, allowed targets] with the job assigned to technicianA.
    $cases = [
        ['cashierA', 'received', ['for_diagnosis', 'cancelled']],
        ['cashierA', 'for_diagnosis', ['cancelled']],
        ['cashierA', 'in_progress', []],
        ['cashierA', 'ready_for_pickup', ['released']],
        ['technicianA', 'received', []],
        ['technicianA', 'for_diagnosis', ['awaiting_approval', 'unrepairable']],
        ['technicianA', 'awaiting_approval', ['in_progress']],
        ['technicianA', 'in_progress', ['awaiting_parts', 'for_quality_testing']],
        ['technicianA', 'for_quality_testing', ['ready_for_pickup', 'in_progress']],
        ['technicianA', 'ready_for_pickup', []],
        ['managerA', 'in_progress', ['awaiting_parts', 'for_quality_testing', 'cancelled']],
        ['managerA', 'ready_for_pickup', ['released', 'cancelled']],
    ];

    foreach ($cases as [$who, $from, $expected]) {
        $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id, 'status_code' => $from]);
        $allowed = collect(RepairWorkflow::allowedFor($this->s->{$who}, $job))->map->value->all();

        expect($allowed)->toBe($expected, "{$who} from {$from}");
    }
});

// Uploads

it('rejects files that only pretend to be images', function () {
    Storage::fake('local');
    Storage::fake('public');
    // Real uploaded files, so the type is read from the content as in a live request.
    // (Fake test files report a type based on their name.)
    $real = function (string $name, string $content) {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    };
    $html = $real('photo.png', '<html><script>alert(1)</script></html>');
    $php = $real('photo.jpg', '<?php echo "x"; ?>');
    $polyglot = $real('photo.png', "GIF89a<?php system('id'); ?>");
    $category = ProductCategory::factory()->create(['organization_id' => $this->s->organization->id]);

    foreach ([$html, $php, $polyglot] as $file) {
        $this->actingAs($this->s->cashierA)->post(route('repairs.store'), [
            'branch_id' => $this->s->a->id, 'customer_mode' => 'new', 'new_customer_name' => 'A B', 'new_customer_phone' => '09171234567',
            'device_mode' => 'new', 'brand_text' => 'X', 'model_text' => 'Y', 'reported_problem' => 'Z', 'photos' => [$file],
        ])->assertSessionHasErrors('photos.0');

        $this->actingAs($this->s->owner)->post(route('catalog.products.store'), [
            'sku' => 'IMG-'.uniqid(), 'name' => 'P', 'category_id' => $category->id, 'selling_price' => '1.00',
            'reorder_level' => 0, 'unit' => 'pc', 'image' => $file,
        ])->assertSessionHasErrors('image');
    }

    expect(RepairJob::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('rejects product images over 2 MB', function () {
    Storage::fake('public');
    $category = ProductCategory::factory()->create(['organization_id' => $this->s->organization->id]);

    $this->actingAs($this->s->owner)->post(route('catalog.products.store'), [
        'sku' => 'BIG-1', 'name' => 'P', 'category_id' => $category->id, 'selling_price' => '1.00', 'reorder_level' => 0, 'unit' => 'pc',
        'image' => UploadedFile::fake()->image('big.jpg')->size(2049),
    ])->assertSessionHasErrors('image');
});

it('does not serve a photo through another job\'s address', function () {
    Storage::fake('local');
    $base = [
        'branch_id' => $this->s->a->id, 'customer_mode' => 'new', 'new_customer_name' => 'A B',
        'device_mode' => 'new', 'brand_text' => 'X', 'model_text' => 'Y', 'reported_problem' => 'Z',
    ];
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), $base + ['new_customer_phone' => '09171234567', 'photos' => [UploadedFile::fake()->image('a.jpg')]]);
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), $base + ['new_customer_phone' => '09181234567', 'confirm_duplicate' => true]);
    [$withPhoto, $without] = RepairJob::query()->orderBy('id')->get();
    $photo = RepairPhoto::query()->firstOrFail();

    $this->actingAs($this->s->cashierA)->get(route('repairs.photos.show', [$withPhoto, $photo->id]))->assertOk();
    $this->actingAs($this->s->cashierA)->get(route('repairs.photos.show', [$without, $photo->id]))->assertNotFound();
});
