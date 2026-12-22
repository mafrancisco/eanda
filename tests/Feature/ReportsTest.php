<?php

/**
 * Phase 5 (task 5.11). Dashboards and reports read the same numbers, honour every filter, never show
 * another branch or organization, follow the role matrix, and export to Excel and PDF.
 */

use App\Enums\MovementType;
use App\Enums\RoleName;
use App\Jobs\ExportReport;
use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\ReportReadyNotification;
use App\Reports\ReportFilters;
use App\Reports\ReportRegistry;
use App\Reports\ReportRunner;
use App\Services\BranchContext;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\TransactionService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $this->s = scenario();
    $org = $this->s->organization->id;
    $this->product = Product::factory()->create(['organization_id' => $org, 'name' => 'Clear case', 'cost_price' => '100.00', 'selling_price' => '250.00']);
    $this->service = Service::factory()->create(['organization_id' => $org, 'name' => 'Screen protector fitting', 'standard_price' => '300.00']);
    $this->customer = Customer::factory()->create(['organization_id' => $org]);
    foreach ([[$this->s->a, 50], [$this->s->b, 30]] as [$branch, $quantity]) {
        app(InventoryService::class)->move($this->s->owner, $branch, $this->product, MovementType::PurchaseReceipt, $quantity, $branch, '100.00');
    }
});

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

/** The props of an Inertia page response. */
function pageProps(TestResponse $response): array
{
    return $response->assertOk()->viewData('page')['props'];
}

/** Three sales: two in Alpha (one only part paid) and one in Bravo. */
function threeSales(object $t): void
{
    ringUp($t->s->cashierA, $t->s->a, [['type' => 'product', 'id' => $t->product->id, 'quantity' => 2]]);
    ringUp($t->s->cashierA, $t->s->a, [['type' => 'product', 'id' => $t->product->id, 'quantity' => 1], ['type' => 'service', 'id' => $t->service->id, 'quantity' => 1]], '200.00', $t->customer->id);
    ringUp($t->s->cashierB, $t->s->b, [['type' => 'product', 'id' => $t->product->id, 'quantity' => 1]]);
}

it('shows the same figures on the dashboard as in the reports', function () {
    threeSales($this);
    $card = fn (array $props, string $key) => collect($props['kpis'])->firstWhere('key', $key)['value'] ?? null;

    // The owner works with "All branches" chosen in the switcher.
    $this->withSession([BranchContext::SESSION_KEY => 'all']);
    $central = pageProps($this->actingAs($this->s->owner)->get(route('dashboard')));
    expect($central['view'])->toBe('overview')->and($central['scope'])->toBe('central')
        ->and($card($central, 'sales_today'))->toBe('1300.00')
        ->and($card($central, 'sales_month'))->toBe('1300.00')
        ->and($card($central, 'outstanding'))->toBe('350.00')
        ->and($card($central, 'inventory_value'))->toBe(bcmul((string) (50 + 30 - 4), '100', 2));

    // The reports the cards link to, over the same range, say the same.
    $monthly = pageProps($this->actingAs($this->s->owner)->get(route('reports.show', ['daily-sales'])));
    $owed = pageProps($this->actingAs($this->s->owner)->get(route('reports.show', ['outstanding-balances'])));
    expect($monthly['totals']['sales'])->toBe($card($central, 'sales_month'))
        ->and($monthly['totals']['collections'])->toBe('950.00')
        ->and($owed['totals']['balance'])->toBe($card($central, 'outstanding'));

    // And both agree with the raw ledger.
    expect((string) DB::table('transactions')->where('status', 'completed')->sum('grand_total'))->toBe('1300.00');

    // A manager's dashboard covers their branch only.
    $branch = pageProps($this->actingAs($this->s->managerA)->get(route('dashboard')));
    expect($branch['scope'])->toBe('branch')->and($card($branch, 'sales_month'))->toBe('1050.00')
        ->and(collect($branch['overview'])->pluck('name')->all())->toBe(['Alpha']);
});

it('narrows every figure to the chosen branch', function () {
    threeSales($this);
    $props = pageProps($this->actingAs($this->s->owner)->get(route('dashboard', ['branch' => $this->s->b->id])));
    expect(collect($props['kpis'])->firstWhere('key', 'sales_month')['value'])->toBe('250.00');

    $report = pageProps($this->actingAs($this->s->owner)->get(route('reports.show', ['sales-by-branch', 'branch' => $this->s->a->id])));
    expect($report['totals']['sales'])->toBe('1050.00');

    $branchPage = pageProps($this->actingAs($this->s->owner)->get(route('dashboard.branch', $this->s->b)));
    expect(collect($branchPage['kpis'])->firstWhere('key', 'sales_today')['value'])->toBe('250.00');
});

it('rejects filters that are malformed or outside what the user may see', function (array $query) {
    $this->actingAs($this->s->managerA)->from(route('reports.index'))
        ->get(route('reports.show', ['daily-sales', ...$query]))
        ->assertRedirect()->assertSessionHasErrors();
})->with([
    'bad date' => [['from' => '22/12/2026']],
    'end before start' => [['from' => '2026-12-10', 'to' => '2026-12-01']],
    'range too long' => [['from' => '2020-01-01', 'to' => '2026-01-01']],
    'unknown type' => [['type' => 'lottery']],
    'unknown repair status' => [['status' => 'teleported']],
    'branch that is not a number' => [['branch' => 'other']],
]);

it('never shows another branch or organization in any report', function () {
    threeSales($this);
    // A second shop with its own branch, people and sale.
    $other = Organization::factory()->create();
    $far = Branch::factory()->for($other)->create(['code' => 'ZZZ', 'name' => 'Zulu']);
    $farOwner = User::factory()->forBranch($far, RoleName::Owner->value)->create();
    $farCashier = User::factory()->forBranch($far, RoleName::Cashier->value)->create();
    $farProduct = Product::factory()->create(['organization_id' => $other->id, 'selling_price' => '999.00']);
    app(InventoryService::class)->move($farOwner, $far, $farProduct, MovementType::PurchaseReceipt, 5, $far, '10.00');
    ringUp($farCashier, $far, [['type' => 'product', 'id' => $farProduct->id, 'quantity' => 1]]);

    $runner = app(ReportRunner::class);
    $range = ['from' => now('Asia/Manila')->subDays(30)->toDateString(), 'to' => now('Asia/Manila')->toDateString()];

    // Manager B sees Bravo only. The other shop's owner sees neither Alpha nor Bravo.
    foreach ([[$this->s->managerB, ['Alpha', 'Zulu']], [$farOwner, ['Alpha', 'Bravo']]] as [$viewer, $hidden]) {
        foreach (ReportRegistry::visibleTo($viewer) as $report) {
            $response = $this->actingAs($viewer)->get(route('reports.show', [$report->key(), ...$range]))->assertOk();
            $f = ReportFilters::fromRequest(Request::create('/', 'GET', $range), $viewer->fresh());
            $text = json_encode(iterator_to_array($runner->rows($report, $f, $viewer), false));
            foreach ($hidden as $name) {
                expect(str_contains($text, $name))->toBeFalse("{$report->key()} shows {$name} to {$viewer->username}")
                    ->and(str_contains($response->getContent(), "\"{$name}\""))->toBeFalse("{$report->key()} page shows {$name}");
            }
        }
    }

    // Dashboards and the branch dashboard route keep to the user's own branches.
    expect(collect(pageProps($this->actingAs($farOwner)->get(route('dashboard')))['kpis'])->firstWhere('key', 'sales_today')['value'])->toBe('999.00');
    $this->actingAs($this->s->managerB)->get(route('dashboard.branch', $this->s->a))->assertNotFound();
    $this->actingAs($farOwner)->get(route('dashboard.branch', $this->s->a))->assertNotFound();
    $this->actingAs($farOwner)->from(route('reports.index'))->get(route('reports.show', ['daily-sales', 'branch' => $this->s->a->id]))->assertSessionHasErrors('branch');
    $this->actingAs($this->s->managerA)->from(route('reports.index'))->get(route('reports.show', ['daily-sales', 'branch' => $this->s->b->id]))->assertSessionHasErrors('branch');
    $this->actingAs($this->s->managerA)->from(route('reports.index'))->get(route('dashboard', ['branch' => $this->s->b->id]))->assertSessionHasErrors('branch');
});

it('follows the role matrix for dashboards and reports', function () {
    $keys = fn (User $u) => collect(ReportRegistry::visibleTo($u))->map->key()->all();
    $groups = fn (User $u) => collect(ReportRegistry::visibleTo($u))->map->group()->unique()->sort()->values()->all();

    expect(count($keys($this->s->owner)))->toBe(count(ReportRegistry::all()))
        ->and(count($keys($this->s->managerA)))->toBe(count(ReportRegistry::all()))
        ->and($keys($this->s->cashierA))->toBe([])
        ->and($groups($this->s->technicianA))->toBe(['repairs'])
        ->and($groups($this->s->inventoryA))->toBe(['inventory'])
        ->and(in_array('valuation', $keys($this->s->inventoryA), true))->toBeTrue();

    $this->actingAs($this->s->cashierA)->get(route('reports.index'))->assertForbidden();
    $this->actingAs($this->s->technicianA)->get(route('reports.show', ['profit-summary']))->assertForbidden();
    $this->actingAs($this->s->technicianA)->get(route('reports.show', ['repairs-pending']))->assertOk();
    $this->actingAs($this->s->technicianA)->get(route('reports.export', ['repairs-pending', 'xlsx']))->assertForbidden();
    $this->actingAs($this->s->inventoryA)->get(route('reports.show', ['daily-sales']))->assertForbidden();
    $this->actingAs($this->s->managerA)->get(route('reports.show', ['no-such-report']))->assertNotFound();

    // Each role lands on its own dashboard.
    $view = fn (User $u) => pageProps($this->actingAs($u)->get(route('dashboard')))['view'];
    expect($view($this->s->superAdmin))->toBe('overview')
        ->and($view($this->s->cashierA))->toBe('cashier')
        ->and($view($this->s->technicianA))->toBe('technician')
        ->and($view($this->s->inventoryA))->toBe('inventory');
    $this->actingAs($this->s->cashierA)->get(route('dashboard.branch', $this->s->a))->assertNotFound();

    // Without cost access the inventory value card disappears, and so does the valuation report.
    Role::findByName(RoleName::BranchManager->value)->revokePermissionTo('products.view-cost');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $manager = $this->s->managerA->fresh();
    expect(collect(pageProps($this->actingAs($manager)->get(route('dashboard')))['kpis'])->pluck('key'))->not->toContain('inventory_value')
        ->and($keys($manager))->not->toContain('valuation');
});

it('limits a technician to their own repair jobs', function () {
    $other = User::factory()->forBranch($this->s->a, RoleName::Technician->value)->create();
    $mine = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id, 'tracking_number' => 'AAA-RJ-000001-0001']);
    $theirs = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'technician_id' => $other->id, 'tracking_number' => 'AAA-RJ-000001-0002']);

    $rows = collect(pageProps($this->actingAs($this->s->technicianA)->get(route('reports.show', ['repairs-pending'])))['rows']['rows'])->pluck('tracking');
    expect($rows->all())->toBe([$mine->tracking_number]);

    $all = collect(pageProps($this->actingAs($this->s->managerA)->get(route('reports.show', ['repairs-pending'])))['rows']['rows'])->pluck('tracking');
    expect($all->sort()->values()->all())->toBe([$mine->tracking_number, $theirs->tracking_number]);
});

it('flags sold lines with no cost instead of counting them as free', function () {
    ringUp($this->s->cashierA, $this->s->a, [['type' => 'product', 'id' => $this->product->id, 'quantity' => 2], ['type' => 'service', 'id' => $this->service->id, 'quantity' => 1]]);

    $props = pageProps($this->actingAs($this->s->managerA)->get(route('reports.show', ['profit-summary'])));
    $line = fn (string $name) => collect($props['rows']['rows'])->firstWhere('line', $name)['amount'];
    expect($line('Cost of goods sold'))->toBe('200.00')
        ->and($line('Net sales (tax included)'))->toBe('800.00')
        ->and($props['notes'])->toHaveCount(1)
        ->and($props['notes'][0])->toContain('1 line(s) sold for 300.00');
});

it('puts each sale on the shop\'s own calendar day', function () {
    // 17:30 UTC on 1 March is 01:30 on 2 March in Manila.
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-01 17:30:00', 'UTC'));
    ringUp($this->s->cashierA, $this->s->a, [['type' => 'product', 'id' => $this->product->id, 'quantity' => 1]]);
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-05 04:00:00', 'UTC'));

    $props = pageProps($this->actingAs($this->s->managerA)->get(route('reports.show', ['daily-sales', 'from' => '2026-03-01', 'to' => '2026-03-02'])));
    $byDay = collect($props['rows']['rows'])->pluck('sales', 'period');
    expect(array_values($byDay->all()))->toBe(['0.00', '250.00'])
        ->and($props['totals']['sales'])->toBe('250.00');
    Carbon::setTestNow();
});

it('exports to Excel and PDF with the rows on screen', function () {
    threeSales($this);

    $xlsx = $this->actingAs($this->s->managerA)->get(route('reports.export', ['sales-by-branch', 'xlsx']))->assertOk();
    expect($xlsx->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $reader = new Reader;
    $reader->open($xlsx->baseResponse->getFile()->getPathname());
    $cells = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $cells[] = array_map(fn ($v) => (string) ($v instanceof DateTimeInterface ? $v->format('Y-m-d') : $v), $row->toArray());
        }
    }
    $reader->close();
    $flat = collect($cells)->flatten();
    expect($flat)->toContain('Alpha')->and($flat)->not->toContain('Bravo')->and($flat->contains(fn ($v) => str_starts_with($v, '1050')))->toBeTrue();

    $pdf = $this->actingAs($this->s->managerA)->get(route('reports.export', ['sales-by-branch', 'pdf']))->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and(substr($pdf->streamedContent(), 0, 4))->toBe('%PDF');

    $this->actingAs($this->s->managerA)->get(route('reports.print', ['sales-by-branch']))->assertOk()->assertSee('Alpha')->assertDontSee('Bravo');
    expect(DB::table('audit_logs')->where('event', 'report.exported')->count())->toBe(2);
});

it('queues a large export, notifies the user, and lets only them download it', function () {
    Queue::fake();
    $from = now('Asia/Manila')->subDays(600)->toDateString();

    // Six hundred daily rows is too many for a PDF made on the spot.
    $this->actingAs($this->s->managerA)->from(route('reports.index'))->get(route('reports.export', ['daily-sales', 'pdf', 'from' => $from]))->assertRedirect();
    Queue::assertPushed(ExportReport::class, fn (ExportReport $job) => $job->userId === $this->s->managerA->id && $job->format === 'pdf');

    Storage::fake(ExportReport::DISK);
    $f = ReportFilters::fromRequest(Request::create('/', 'GET', ['from' => $from]), $this->s->managerA);
    app()->call([new ExportReport($this->s->managerA->id, 'daily-sales', $f->toArray(), 'xlsx'), 'handle']);

    $note = $this->s->managerA->notifications()->firstOrFail();
    expect($note->data['kind'])->toBe(ReportReadyNotification::KIND);
    Storage::disk(ExportReport::DISK)->assertExists($note->data['export_path']);

    $this->actingAs($this->s->managerB)->get(route('reports.downloads.show', $note->id))->assertNotFound();
    $this->actingAs($this->s->managerA)->get(route('reports.downloads.show', $note->id))->assertOk()->assertDownload();

    // A job whose user lost access does nothing.
    app()->call([new ExportReport($this->s->cashierA->id, 'daily-sales', $f->toArray(), 'xlsx'), 'handle']);
    expect($this->s->cashierA->notifications()->count())->toBe(0);

    // Files older than a week are pruned, and the link then says the file has expired.
    $disk = Storage::disk(ExportReport::DISK);
    $disk->put('exports/'.$this->s->managerA->id.'/fresh.xlsx', 'x');
    touch($disk->path($note->data['export_path']), now()->subDays(8)->getTimestamp());
    $this->artisan('reports:prune-exports')->assertSuccessful();
    $disk->assertMissing($note->data['export_path']);
    $disk->assertExists('exports/'.$this->s->managerA->id.'/fresh.xlsx');
    $this->actingAs($this->s->managerA)->get(route('reports.downloads.show', $note->id))->assertStatus(410);
});

it('renders every report page and its print view', function () {
    threeSales($this);
    foreach (ReportRegistry::all() as $report) {
        $this->actingAs($this->s->owner)->get(route('reports.show', [$report->key()]))
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('reports/Show')->where('report.key', $report->key()));
        $this->actingAs($this->s->owner)->get(route('reports.print', [$report->key()]))->assertOk();
    }
    expect(CashDrawer::withoutGlobalScopes()->count())->toBe(2);
});
