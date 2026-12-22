<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\CheckoutRequest;
use App\Http\Requests\Pos\QuoteRequest;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Services\BranchContext;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\SettingsService;
use App\Services\TransactionService;
use App\Support\Code39;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The point of sale. Everything here needs pos.use, and sells in one branch at a time. */
class PosController extends Controller
{
    public const SIZES = ['58mm', '80mm', 'a4'];

    /** Printed on the test page so a scanner can read it back. */
    public const TEST_CODE = 'HW-TEST-0001';

    public function __construct(
        private readonly BranchContext $context,
        private readonly TransactionService $transactions,
        private readonly CashDrawerService $drawers,
        private readonly SettingsService $settings,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $branch = $this->context->current($user);
        $sales = $branch ? $this->settings->group($branch->organization_id, 'sales') : [];
        $drawer = $branch ? $this->drawers->openFor($user, $branch->id) : null;

        return Inertia::render('pos/Index', [
            // Selling needs one branch. All-branch users pick one in the branch switcher first.
            'branch' => $branch ? ['id' => $branch->id, 'name' => $branch->name] : null,
            'drawer' => $drawer ? [
                'id' => $drawer->id,
                'opened_at' => $drawer->opened_at->toIso8601String(),
                'opening_balance' => $drawer->opening_balance,
            ] : null,
            'methods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort_order')->get()
                ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name, 'is_cash' => $m->isCash(), 'requires_reference' => $m->requires_reference])->values(),
            'sales' => [
                'tax_label' => $sales['tax_label'] ?? 'VAT',
                'tax_rate' => $sales['tax_rate'] ?? '0.00',
                'tax_inclusive' => (bool) ($sales['prices_tax_inclusive'] ?? true),
                'discount_limit' => $sales['cashier_max_discount_percent'] ?? '0.00',
                'walk_in_partial' => (bool) ($sales['allow_walk_in_partial_payment'] ?? false),
            ],
            'can' => [
                'discount' => $user->can('discounts.apply'),
                'overrideLimit' => $user->can('discounts.override-limit'),
                'overridePrice' => $user->can('prices.override'),
                'acceptPayments' => $user->can('payments.accept'),
                'openDrawer' => $user->can('cash-drawer.open-close'),
                'allowNegative' => $user->can('inventory.allow-negative'),
            ],
        ]);
    }

    /** A page to test the scanner, with a test printout at each paper size. */
    public function hardware(): Response
    {
        return Inertia::render('pos/Hardware', ['sizes' => self::SIZES, 'code' => self::TEST_CODE]);
    }

    public function hardwarePrint(Request $request, string $size): View
    {
        abort_unless(in_array($size, self::SIZES, true), 404);

        return view('print.hardware-test', [
            'title' => 'Print test',
            'reference' => $size,
            'size' => $size,
            'sizeLabel' => $size === 'a4' ? 'A4' : str_replace('mm', ' mm', $size),
            'date' => now($request->user()->organization->timezone)->format('M j, Y g:i A'),
            'code' => self::TEST_CODE,
            'barcode' => Code39::svg(self::TEST_CODE),
            'sizeUrls' => array_combine(self::SIZES, array_map(fn (string $s) => route('pos.hardware.print', $s), self::SIZES)),
            'backUrl' => route('pos.hardware'),
            'backLabel' => 'Back to hardware check',
        ]);
    }

    /** Products, services and packages matching what was typed or scanned. */
    public function search(Request $request, InventoryService $inventory): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['q' => ['required', 'string', 'min:1', 'max:100']]);
        $term = trim($data['q']);
        $branch = $this->context->current($user);
        $like = fn (Builder $q, array $columns) => $q->where(function (Builder $q) use ($term, $columns) {
            foreach ($columns as $i => $column) {
                $i === 0 ? $q->where($column, 'like', "%{$term}%") : $q->orWhere($column, 'like', "%{$term}%");
            }
        });

        /** @var Collection<int, Product> $products */
        $products = $like(Product::query()->where('is_active', true), ['name', 'sku', 'barcode'])->orderBy('name')->limit(12)->get();
        /** @var Collection<int, Service> $services */
        $services = $like(Service::query()->where('is_active', true), ['name', 'code'])->orderBy('name')->limit(6)->get();
        /** @var Collection<int, ServicePackage> $packages */
        $packages = $like(ServicePackage::query()->where('is_active', true), ['name', 'code'])->orderBy('name')->limit(4)->get();

        $results = collect()
            ->merge($products->map(fn (Product $p) => [
                'type' => 'product', 'id' => $p->id, 'name' => $p->name, 'code' => $p->sku, 'price' => $p->selling_price,
                'on_hand' => $branch ? $inventory->onHand($branch, $p) : null,
                // A scanned barcode or typed SKU that matches exactly goes straight into the cart.
                'exact' => strcasecmp((string) $p->barcode, $term) === 0 || strcasecmp($p->sku, $term) === 0,
            ]))
            ->merge($services->map(fn (Service $s) => [
                'type' => 'service', 'id' => $s->id, 'name' => $s->name, 'code' => $s->code, 'price' => $s->standard_price, 'on_hand' => null,
                'exact' => strcasecmp($s->code, $term) === 0,
            ]))
            ->merge($packages->map(fn (ServicePackage $p) => [
                'type' => 'package', 'id' => $p->id, 'name' => $p->name, 'code' => $p->code, 'price' => $p->price, 'on_hand' => null,
                'exact' => strcasecmp($p->code, $term) === 0,
            ]))
            ->sortByDesc('exact')->values();

        return response()->json(['results' => $results]);
    }

    public function customers(Request $request): JsonResponse
    {
        $term = trim($request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);
        $digits = preg_replace('/^(63|0)/', '', preg_replace('/\D+/', '', $term) ?? '') ?? '';

        $customers = Customer::query()
            ->where(fn ($q) => $q->where('full_name', 'like', "%{$term}%")->orWhere('customer_code', 'like', "%{$term}%")
                ->when(strlen($digits) >= 3, fn ($q) => $q->orWhere('phone_normalized', 'like', "%{$digits}%")))
            ->orderBy('full_name')->limit(8)->get();

        return response()->json(['customers' => $customers->map(fn (Customer $c) => [
            'id' => $c->id, 'customer_code' => $c->customer_code, 'full_name' => $c->full_name, 'phone' => $c->phone,
        ])->values()]);
    }

    public function quote(QuoteRequest $request): JsonResponse
    {
        abort_unless($request->user()->canAccessBranch($request->integer('branch_id')), 403);

        return response()->json($this->transactions->quote($request->user(), $request->branch(), $request->validated()));
    }

    public function checkout(CheckoutRequest $request): RedirectResponse
    {
        $transaction = $this->transactions->checkout($request->user(), $request->branch(), $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sale :number recorded.', ['number' => $transaction->transaction_number])]);

        return to_route('transactions.show', $transaction);
    }
}
