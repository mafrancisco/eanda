<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\ExpenseCategory;
use App\Models\InventoryStock;
use App\Models\InventoryTransfer;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\CustomerService;
use App\Services\ExpenseService;
use App\Services\InventoryService;
use App\Services\PaymentService;
use App\Services\PurchaseOrderService;
use App\Services\StockReceivingService;
use App\Services\StockTransferService;
use App\Services\TransactionReversalService;
use App\Services\TransactionService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\Concerns\DemoTimeline;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Three months of shop operations: opening stock, weekly purchase orders with approval, receiving
 * and supplier payments, transfers between branches, daily cash drawers, counter sales, partial
 * payments settled later, voids, refunds and expenses. Every step goes through the service the
 * screens use, as the staff member who would do it, on the shared demo timeline.
 * Needs DemoFoundationSeeder and DemoCatalogSeeder first. Never run in production.
 */
class DemoOperationsSeeder extends Seeder
{
    /** Days of history before today. Day 0 is the day the shop opened. */
    public const DAYS = 90;

    private const OPENING_FLOAT = '2000.00';

    /** Counter favourites. They sell several times as often as anything else. */
    private const BEST_SELLERS = ['TMP-65', 'CBL-TYC', 'CSE-CLR', 'CHG-20W', 'AUD-EAR'];

    /** The supplier stopped making it halfway through, so the branches sell out. */
    private const DISCONTINUED = 'AUD-BTE';

    /** Average counter sales on a weekday, per branch. Saturdays are busier and trade grows over the period. */
    private const DAILY_SALES = ['MNL' => 7, 'QC' => 5, 'MKT' => 6];

    private const MONTHLY = [
        'MNL' => ['rent' => '35000.00', 'utilities' => [5200, 7400], 'salaries' => '42000.00'],
        'QC' => ['rent' => '24000.00', 'utilities' => [3600, 5200], 'salaries' => '33000.00'],
        'MKT' => ['rent' => '48000.00', 'utilities' => [4400, 6500], 'salaries' => '36000.00'],
    ];

    private const SUPPLIERS = [
        ['SUP-0001', 'Metro Parts Trading', 'Elmer Go', '(02) 8711 2233', 'orders@metroparts.test', 'Net 15', ['Screens', 'Batteries', 'Charging Ports']],
        ['SUP-0002', 'Gadget Hub Distribution', 'Cherry Lim', '0917 555 0102', 'sales@gadgethub.test', 'Net 30', ['Chargers & Cables', 'Audio']],
        ['SUP-0003', 'CaseWorld Supplies', 'Dante Sy', '0918 555 0199', 'hello@caseworld.test', 'Cash on delivery', ['Cases & Protectors']],
    ];

    private const CUSTOMERS = [
        'Aileen Corpuz', 'Benjie Matias', 'Carmela Ignacio', 'Danilo Robles', 'Elaine Sison', 'Ferdinand Yap',
        'Grace Mercado', 'Hector Valdez', 'Ivy Pineda', 'Joel Abad', 'Karen Lacson', 'Lito Dizon',
        'Monica Esguerra', 'Nestor Bernal', 'Olivia Quiambao', 'Pia Gatchalian',
    ];

    private DemoTimeline $timeline;

    private Randomizer $random;

    private Organization $organization;

    private string $timezone;

    private CarbonImmutable $opening;

    /** @var array<string, array{branch: Branch, cashier: User, manager: User, inventory: User}> */
    private array $staff = [];

    /** @var Collection<string, Product> keyed by SKU */
    private Collection $products;

    /** @var array<string, int> supplier id by product category name */
    private array $supplierFor = [];

    /** @var list<int> */
    private array $customers = [];

    /** @var array<string, int> payment method id by code */
    private array $methods = [];

    /** @var array<string, int> expense category id by name */
    private array $categories = [];

    /** @var array<string, int> planned sale key => transaction id */
    private array $sales = [];

    /** @var array<string, list<int>> purchase order ids by plan key */
    private array $orders = [];

    /** @var array<string, int> transfer id by plan key */
    private array $transfers = [];

    private int $reference = 100000;

    public function run(): void
    {
        $standalone = ! app()->bound(DemoTimeline::class);
        $this->timeline = $standalone ? new DemoTimeline(CarbonImmutable::now()) : app(DemoTimeline::class);
        $this->random = new Randomizer(new Mt19937(2027));

        $this->organization = Organization::query()->where('name', 'FixPoint Mobile Repair')->firstOrFail();
        $this->timezone = $this->organization->timezone;
        $this->opening = $this->timeline->now->timezone($this->timezone)->startOfDay()->subDays(self::DAYS);
        $this->load();

        $this->at(0, '07:30', fn () => $this->setUp());
        foreach ($this->staff as $code => $_) {
            $this->at(0, '08:00', fn () => $this->openingStock($code));
        }

        for ($day = 0; $day <= self::DAYS; $day++) {
            if ($this->date($day)->isSunday()) {
                continue;
            }
            foreach (array_keys($this->staff) as $code) {
                $this->planDay($code, $day);
            }
        }

        // One customer always leaves a balance on the last working day before today, so outstanding balances never come out empty.
        $lastDay = $this->date(self::DAYS - 1)->isSunday() ? self::DAYS - 2 : self::DAYS - 1;
        $this->at($lastDay, '11:40', fn () => $this->sale('QC', 'QC:on-account', true, true, false));

        if ($standalone) {
            $this->timeline->run();
            Auth::guard()->forgetUser();
        }
    }

    private function load(): void
    {
        foreach (Branch::query()->where('organization_id', $this->organization->id)->get() as $branch) {
            $code = strtolower($branch->code);
            $this->staff[$branch->code] = [
                'branch' => $branch,
                'cashier' => User::query()->where('username', "cashier.{$code}")->firstOrFail(),
                'manager' => User::query()->where('username', "manager.{$code}")->firstOrFail(),
                'inventory' => User::query()->where('username', "inventory.{$code}")->firstOrFail(),
            ];
        }
        $this->products = Product::query()->where('organization_id', $this->organization->id)->with('category')->get()->keyBy('sku');
        $this->methods = PaymentMethod::query()->where('organization_id', $this->organization->id)->pluck('id', 'code')->all();
        $this->categories = ExpenseCategory::query()->where('organization_id', $this->organization->id)->pluck('id', 'name')->all();
    }

    /** Suppliers and the regular customers who buy at the counter. */
    private function setUp(): void
    {
        $this->actAs(User::query()->where('username', 'owner')->firstOrFail());
        foreach (self::SUPPLIERS as [$code, $name, $contact, $phone, $email, $terms, $categories]) {
            $supplier = Supplier::query()->create([
                'code' => $code, 'name' => $name, 'contact_person' => $contact, 'phone' => $phone,
                'email' => $email, 'payment_terms' => $terms, 'is_active' => true,
            ]);
            foreach ($categories as $category) {
                $this->supplierFor[$category] = $supplier->id;
            }
        }
        // Each product's usual supplier, as an owner would set it on the product form.
        foreach ($this->products as $product) {
            $product->update(['supplier_id' => $this->supplierFor[$product->category->name]]);
        }

        $front = $this->staff['MNL']['cashier'];
        $this->actAs($front);
        foreach (self::CUSTOMERS as $i => $name) {
            $this->customers[] = app(CustomerService::class)->create([
                'full_name' => $name,
                'phone' => '0917'.str_pad((string) (2100000 + $i * 7919), 7, '0', STR_PAD_LEFT),
                'email' => $i % 2 === 0 ? strtolower(str_replace(' ', '.', $name)).'@example.test' : null,
            ], $front)->id;
        }
    }

    private function openingStock(string $code): void
    {
        $staff = $this->staff[$code];
        $this->actAs($staff['inventory']);
        $factor = $code === 'MNL' ? 4 : 3;

        foreach ($this->products->groupBy(fn (Product $p) => $this->supplierFor[$p->category->name]) as $supplierId => $products) {
            app(StockReceivingService::class)->receive($staff['inventory'], $staff['branch'], [
                'supplier_id' => $supplierId,
                'supplier_invoice_no' => 'OPEN-'.$code.'-'.$supplierId,
                'reason' => 'Opening stock',
                'items' => $products->map(fn (Product $p) => [
                    'product_id' => $p->id,
                    'quantity' => $p->reorder_level * $factor + $this->random->getInt(2, 6),
                    'unit_cost' => (string) $p->cost_price,
                ])->values()->all(),
            ]);
        }
    }

    private function planDay(string $code, int $day): void
    {
        $date = $this->date($day);
        $staff = $this->staff[$code];
        $last = $day === self::DAYS;

        // Yesterday's drawers are reviewed before opening. Makati's latest one waits, to show the reminder.
        if ($day > 0 && ! ($last && $code === 'MKT')) {
            $this->at($day, '08:45', fn () => $this->reconcile($code));
        }
        $this->at($day, '09:00', function () use ($staff) {
            $this->actAs($staff['cashier']);
            app(CashDrawerService::class)->open($staff['cashier'], $staff['branch'], self::OPENING_FLOAT);
        });

        $growth = 0.8 + 0.45 * $day / self::DAYS;
        $count = max(1, (int) round(self::DAILY_SALES[$code] * ($date->isSaturday() ? 1.4 : 1.0) * $growth) + $this->random->getInt(-2, 2));
        $voidAt = $this->chance(12) ? $this->random->getInt(0, $count - 1) : null;
        $refundAt = $this->chance(8) ? $this->random->getInt(0, $count - 1) : null;
        if ($refundAt === $voidAt) {
            $refundAt = null;
        }

        for ($i = 0; $i < $count; $i++) {
            $minutes = 30 + (int) floor(($i + $this->random->getInt(10, 90) / 100) * 480 / $count);
            $time = sprintf('%02d:%02d', 9 + intdiv($minutes, 60), $minutes % 60);
            $key = "{$code}:{$day}:{$i}";
            $named = $this->chance(35);
            $partial = $named && $i !== $voidAt && $i !== $refundAt && $this->chance(8);
            $discount = $this->chance(8);

            $this->at($day, $time, fn () => $this->sale($code, $key, $named, $partial, $discount));

            if ($partial) {
                $this->at($this->openDay($day + $this->random->getInt(2, 8)), '11:15', fn () => $this->settle($code, $key));
            }
            if ($i === $voidAt) {
                $this->at($day, $this->later($time, 12), fn () => $this->void($code, $key));
            }
            if ($i === $refundAt) {
                $this->at($day, $this->later($time, 95), fn () => $this->refund($code, $key));
            }
        }

        if ($this->chance(35)) {
            $amount = $this->random->getInt(80, 450).'.00';
            [$category, $payee, $what] = $this->chance(50)
                ? ['Supplies', 'National Book Store', 'Receipt paper and cleaning supplies']
                : ['Transport', 'Grab Express', 'Courier for parts pickup'];
            $this->at($day, '13:20', fn () => $this->expense($code, 'cashier', $category, $amount, $payee, $what, 'cash'));
        }
        $this->monthly($code, $day, $date);

        if ($date->isMonday()) {
            $this->planPurchasing($code, $day);
        }
        if ($code !== 'MNL' && $day % 10 === ($code === 'QC' ? 4 : 9)) {
            $this->planTransfer($code, $day);
        }

        // A short or over count now and then. A larger gap needs a note.
        $roll = $this->random->getInt(1, 100);
        $variance = $roll <= 6 ? '-50.00' : ($roll <= 12 ? '10.00' : '0.00');
        $this->at($day, '18:05', function () use ($staff, $variance) {
            $this->actAs($staff['cashier']);
            $drawers = app(CashDrawerService::class);
            $drawer = $drawers->openFor($staff['cashier'], $staff['branch']->id);
            if ($drawer !== null) {
                $counted = (string) $drawers->expected($drawer)->add($variance);
                $drawers->close($staff['cashier'], $drawer, $counted, $variance === '0.00' ? null : 'Recounted twice. Difference noted for the manager.');
            }
        });
    }

    private function sale(string $code, string $key, bool $named, bool $partial, bool $discount): void
    {
        $staff = $this->staff[$code];
        $cashier = $staff['cashier'];
        $this->actAs($cashier);

        $cart = ['branch_id' => $staff['branch']->id, 'items' => $this->basket($staff['branch'])];
        if ($named) {
            $cart['customer_id'] = $this->customers[$this->random->getInt(0, count($this->customers) - 1)];
        }
        if ($discount) {
            $cart['discount'] = ['mode' => 'percent', 'value' => '5'];
            $cart['reason'] = 'Returning customer';
        }

        $sales = app(TransactionService::class);
        $total = (string) $sales->quote($cashier, $staff['branch'], $cart)['grand_total'];
        $amount = $partial ? (string) Money::of($total)->percent(50) : $total;
        $method = $this->pickMethod();
        $cart['payments'] = [[
            'payment_method_id' => $this->methods[$method],
            'amount' => $amount,
            'tendered' => $method === 'cash' ? $this->tendered($amount) : null,
            'reference_no' => $method === 'cash' ? null : $this->referenceNo($method),
        ]];

        $this->sales[$key] = $sales->checkout($cashier, $staff['branch'], $cart)->id;
    }

    /**
     * One to three things off the shelf, mostly accessories. Only what the branch has in stock.
     *
     * @return list<array<string, mixed>>
     */
    private function basket(Branch $branch): array
    {
        $onHand = InventoryStock::withoutGlobalScopes()->where('branch_id', $branch->id)->where('quantity_on_hand', '>', 0)->pluck('quantity_on_hand', 'product_id');
        $pool = [];
        foreach ($this->products as $product) {
            if (($onHand[$product->id] ?? 0) > 0) {
                $weight = match (true) {
                    in_array($product->sku, self::BEST_SELLERS, true) => 16,
                    $product->is_service_part => 1,
                    default => 5,
                };
                array_push($pool, ...array_fill(0, $weight, $product));
            }
        }

        $want = $this->pick([1 => 55, 2 => 35, 3 => 10]);
        $items = [];
        $chosen = [];
        for ($n = 0; $n < $want * 3 && count($items) < $want && $pool !== []; $n++) {
            $product = $pool[$this->random->getInt(0, count($pool) - 1)];
            if (isset($chosen[$product->id])) {
                continue;
            }
            $chosen[$product->id] = true;
            $quantity = Money::of((string) $product->selling_price)->compare('300') < 0 && $onHand[$product->id] >= 2 && $this->chance(20) ? 2 : 1;
            $items[] = ['type' => 'product', 'id' => $product->id, 'quantity' => $quantity];

            // Most tempered glass is fitted at the counter.
            if ($product->sku === 'TMP-65' && $this->chance(60)) {
                $items[] = ['type' => 'service', 'id' => $this->service('SCR-PROT'), 'quantity' => 1];
            }
        }

        if ($items === [] || $this->chance(4)) {
            $items[] = ['type' => 'service', 'id' => $this->service($this->chance(50) ? 'DATA-BKP' : 'SW-FLASH'), 'quantity' => 1];
        }

        return $items;
    }

    /** The customer comes back and pays the rest by GCash. */
    private function settle(string $code, string $key): void
    {
        $staff = $this->staff[$code];
        $this->actAs($staff['cashier']);
        $transaction = isset($this->sales[$key]) ? Transaction::query()->find($this->sales[$key]) : null;
        if ($transaction === null || $transaction->status === Transaction::VOIDED) {
            return;
        }
        $owing = $transaction->owing();
        if ($owing->isPositive()) {
            $method = PaymentMethod::query()->findOrFail($this->methods['gcash']);
            app(PaymentService::class)->record($staff['cashier'], $transaction, $method, (string) $owing, null, $this->referenceNo('gcash'));
        }
    }

    private function void(string $code, string $key): void
    {
        $staff = $this->staff[$code];
        $this->actAs($staff['cashier']);
        $transaction = isset($this->sales[$key]) ? Transaction::query()->find($this->sales[$key]) : null;
        if ($transaction === null) {
            return;
        }
        app(TransactionReversalService::class)->void($staff['cashier'], $transaction, 'Rang up the wrong item. Sale entered again.', 'restock', [
            'username' => $staff['manager']->username, 'password' => 'password',
        ]);
    }

    /** One unit of the first product comes back. Every third return is damaged and written off. */
    private function refund(string $code, string $key): void
    {
        $staff = $this->staff[$code];
        $this->actAs($staff['cashier']);
        $transaction = isset($this->sales[$key]) ? Transaction::query()->find($this->sales[$key]) : null;
        $item = $transaction?->items()->where('item_type', 'product')->orderBy('id')->first();
        if ($transaction === null || $item === null) {
            return;
        }
        $damaged = $this->chance(33);
        app(TransactionReversalService::class)->refund(
            $staff['cashier'], $transaction,
            [$item->id => ['quantity' => 1, 'disposition' => $damaged ? 'damage' : 'restock']],
            null,
            $damaged ? 'Item was faulty out of the box.' : 'Customer changed their mind, item unopened.',
            ['username' => $staff['manager']->username, 'password' => 'password'],
        );
    }

    private function reconcile(string $code): void
    {
        $staff = $this->staff[$code];
        $this->actAs($staff['manager']);
        $service = app(CashDrawerService::class);
        $closed = CashDrawer::withoutGlobalScopes()->where('branch_id', $staff['branch']->id)
            ->where('status', CashDrawer::CLOSED)->orderBy('id')->get();
        foreach ($closed as $drawer) {
            $service->reconcile($staff['manager'], $drawer, Money::of((string) $drawer->variance)->isZero() ? null : 'Checked the count with the cashier.');
        }
    }

    /** Rent and utilities early in the month, salaries on the 15th and at month end. Paid by bank transfer. */
    private function monthly(string $code, int $day, CarbonImmutable $date): void
    {
        $costs = self::MONTHLY[$code];
        $first = $this->firstOpenDayFrom($date->startOfMonth());
        $mid = $this->firstOpenDayFrom($date->setDay(15));
        $month = $date->format('F');

        if ($date->isSameDay($first)) {
            $this->at($day, '10:10', fn () => $this->expense($code, 'manager', 'Rent', $costs['rent'], 'Building administration', "Store rent for {$month}", 'bank_transfer'));
            $power = $this->random->getInt(...$costs['utilities']).'.00';
            $this->at($day, '10:20', fn () => $this->expense($code, 'manager', 'Utilities', $power, 'Meralco', "Electricity for {$month}", 'bank_transfer'));
        }
        if ($date->isSameDay($mid) || $date->isSameDay($first)) {
            $this->at($day, '16:30', fn () => $this->expense($code, 'manager', 'Salaries', $costs['salaries'], 'Payroll', 'Staff salaries, half month', 'bank_transfer'));
        }
    }

    /** @param  'cashier'|'manager'  $who */
    private function expense(string $code, string $who, string $category, string $amount, string $payee, string $description, string $method): void
    {
        $staff = $this->staff[$code];
        $actor = $staff[$who];
        $this->actAs($actor);
        app(ExpenseService::class)->record($actor, $staff['branch'], [
            'expense_category_id' => $this->categories[$category],
            'amount' => $amount,
            'expense_date' => now()->timezone($this->timezone)->toDateString(),
            'payee' => $payee,
            'description' => $description,
            'payment_method_id' => $this->methods[$method],
        ]);
    }

    /** Monday: order what runs low, one order per supplier. The manager approves, goods arrive days later, payment follows. */
    private function planPurchasing(string $code, int $day): void
    {
        $key = "{$code}:{$day}";
        $short = $this->chance(25);
        // Quezon City's orders take longer to arrive, so one is always on its way.
        $arrives = $this->openDay($day + ($code === 'QC' ? 9 : 3));

        $this->at($day, '10:00', function () use ($code, $key, $day) {
            $staff = $this->staff[$code];
            $this->actAs($staff['inventory']);
            $inventory = app(InventoryService::class);
            $lines = [];
            foreach ($this->products as $product) {
                $onHand = $inventory->onHand($staff['branch'], $product);
                $discontinued = $product->sku === self::DISCONTINUED && $day > self::DAYS / 2;
                if ($product->reorder_level > 0 && $onHand <= $product->reorder_level * 2 && ! $discontinued) {
                    $drift = $this->random->getInt(-4, 6);
                    $lines[$this->supplierFor[$product->category->name]][] = [
                        'product_id' => $product->id,
                        'quantity' => max($product->reorder_level, $product->reorder_level * 4 - $onHand),
                        'unit_cost' => (string) Money::of((string) $product->cost_price)->percent(100 + $drift),
                    ];
                }
            }
            $service = app(PurchaseOrderService::class);
            foreach ($lines as $supplierId => $items) {
                $order = $service->create($staff['inventory'], $staff['branch'], ['supplier_id' => $supplierId, 'expected_at' => now()->addDays($code === 'QC' ? 9 : 3)->toDateString()], $items);
                $this->orders[$key][] = $service->submit($staff['inventory'], $order)->id;
            }
        });

        $this->at($day, '14:00', function () use ($code, $key) {
            $staff = $this->staff[$code];
            $this->actAs($staff['manager']);
            foreach ($this->orders[$key] ?? [] as $id) {
                $order = PurchaseOrder::query()->findOrFail($id);
                if ($order->status === PurchaseOrder::PENDING_APPROVAL) {
                    app(PurchaseOrderService::class)->approve($staff['manager'], $order);
                }
            }
        });

        $this->at($arrives, '11:00', function () use ($code, $key, $short) {
            $staff = $this->staff[$code];
            $this->actAs($staff['inventory']);
            foreach ($this->orders[$key] ?? [] as $n => $id) {
                $order = PurchaseOrder::query()->with('items')->findOrFail($id);
                $shortLine = $short && $n === 0 ? $order->items->first()?->id : null;
                $lines = $order->items->mapWithKeys(fn ($item) => [$item->id => [
                    'quantity' => $item->id === $shortLine ? intdiv((int) $item->quantity_ordered, 2) : (int) $item->quantity_ordered,
                ]])->all();
                app(StockReceivingService::class)->receiveOrder($staff['inventory'], $order, $lines, 'INV-'.$order->po_number, null);
            }
        });

        if ($short) {
            $this->at($arrives, '15:00', function () use ($code, $key) {
                $staff = $this->staff[$code];
                $this->actAs($staff['manager']);
                $first = $this->orders[$key][0] ?? null;
                $order = $first !== null ? PurchaseOrder::query()->find($first) : null;
                if ($order !== null && $order->status === PurchaseOrder::PARTIALLY_RECEIVED) {
                    app(PurchaseOrderService::class)->close($staff['manager'], $order, 'Supplier is out of stock. The rest goes on next week\'s order.');
                }
            });
        }

        // Paid about ten days after delivery, so the latest orders are still owed.
        $this->at($this->openDay($arrives + 9), '10:30', function () use ($code, $key) {
            $staff = $this->staff[$code];
            $this->actAs($staff['manager']);
            foreach ($this->orders[$key] ?? [] as $id) {
                $order = PurchaseOrder::query()->findOrFail($id);
                $balance = Money::of((string) $order->grand_total)->sub((string) $order->amount_paid);
                if (in_array($order->status, PurchaseOrder::PAYABLE, true) && $balance->isPositive()) {
                    app(PurchaseOrderService::class)->recordPayment($staff['manager'], $order, [
                        'amount' => (string) $balance, 'method' => 'bank_transfer', 'reference_no' => $this->referenceNo('bank_transfer'),
                    ]);
                }
            }
        });
    }

    /** A branch running low asks Manila for stock. Manila approves and sends it, the branch receives it next morning. */
    private function planTransfer(string $code, int $day): void
    {
        $key = "{$code}:{$day}";
        $source = $this->staff['MNL'];

        $this->at($day, '10:30', function () use ($code, $key, $source) {
            $staff = $this->staff[$code];
            $this->actAs($staff['inventory']);
            $inventory = app(InventoryService::class);
            $items = [];
            foreach ($this->products as $product) {
                $here = $inventory->onHand($staff['branch'], $product);
                $there = $inventory->onHand($source['branch'], $product);
                $quantity = min($product->reorder_level * 3 - $here, $there - $product->reorder_level * 2);
                if ($here <= $product->reorder_level * 2 && $quantity >= 1 && count($items) < 3) {
                    $items[] = ['product_id' => $product->id, 'quantity' => $quantity];
                }
            }
            if ($items !== []) {
                $this->transfers[$key] = app(StockTransferService::class)
                    ->request($staff['inventory'], $source['branch'], $staff['branch'], $items, 'Running low before the next delivery.')->id;
            }
        });

        $this->at($day, '11:30', function () use ($key, $source) {
            $this->actAs($source['manager']);
            $transfer = isset($this->transfers[$key]) ? InventoryTransfer::query()->find($this->transfers[$key]) : null;
            $transfer && app(StockTransferService::class)->approve($source['manager'], $transfer);
        });

        $this->at($day, '13:00', function () use ($key, $source) {
            $this->actAs($source['inventory']);
            $transfer = isset($this->transfers[$key]) ? InventoryTransfer::query()->find($this->transfers[$key]) : null;
            $transfer && app(StockTransferService::class)->release($source['inventory'], $transfer);
        });

        $this->at($this->openDay($day + 1), '10:00', function () use ($code, $key) {
            $staff = $this->staff[$code];
            $this->actAs($staff['inventory']);
            $transfer = isset($this->transfers[$key]) ? InventoryTransfer::query()->find($this->transfers[$key]) : null;
            $transfer && app(StockTransferService::class)->receive($staff['inventory'], $transfer);
        });
    }

    private function at(int $day, string $time, \Closure $run): void
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $this->timeline->at($this->date($day)->setTime($hour, $minute)->utc(), $run);
    }

    /** Midnight of a demo day, in the shop's timezone. */
    private function date(int $day): CarbonImmutable
    {
        return $this->opening->addDays($day);
    }

    /** The shop is closed on Sundays, so anything due then happens on Monday. */
    private function openDay(int $day): int
    {
        return $this->date($day)->isSunday() ? $day + 1 : $day;
    }

    private function firstOpenDayFrom(CarbonImmutable $date): CarbonImmutable
    {
        return $date->isSunday() ? $date->addDay() : $date;
    }

    private function later(string $time, int $minutes): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $total = min($hour * 60 + $minute + $minutes, 17 * 60 + 55);

        return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
    }

    private function service(string $code): int
    {
        return (int) Service::query()->where('code', $code)->value('id');
    }

    private function pickMethod(): string
    {
        return $this->pick(['cash' => 58, 'gcash' => 24, 'maya' => 10, 'bank_transfer' => 8]);
    }

    /**
     * @template T of int|string
     *
     * @param  array<T, int>  $weights
     * @return T
     */
    private function pick(array $weights): int|string
    {
        $roll = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $value => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $value;
            }
        }

        return array_key_last($weights);
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    /** Customers hand over round notes most of the time. */
    private function tendered(string $amount): string
    {
        if ($this->chance(25)) {
            return $amount;
        }
        $step = Money::of($amount)->compare('1000') >= 0 ? 500 : 100;

        return (string) ((int) ceil((float) $amount / $step) * $step).'.00';
    }

    private function referenceNo(string $method): string
    {
        $prefix = ['gcash' => 'GC', 'maya' => 'MY', 'bank_transfer' => 'BT'][$method] ?? 'RF';

        return $prefix.(++$this->reference);
    }

    private function actAs(User $user): void
    {
        Auth::guard()->setUser($user);
    }
}
