<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Support\Money;
use App\Support\MovingAverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rings up a sale at the point of sale. In one database transaction it prices the lines, checks the
 * discount, numbers the transaction, takes the stock out, and posts the payments. If anything is
 * refused, nothing is kept.
 */
class TransactionService
{
    public function __construct(
        private readonly SaleCalculator $calculator,
        private readonly InventoryService $inventory,
        private readonly PaymentService $payments,
        private readonly DocumentNumberService $numbers,
        private readonly SettingsService $settings,
        private readonly SnapshotBuilder $snapshots,
        private readonly Reauthenticator $reauth,
        private readonly CashDrawerService $drawers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $cart  validated by CheckoutRequest
     */
    public function checkout(User $actor, Branch $branch, array $cart): Transaction
    {
        abort_unless($actor->can('pos.use') && $actor->canAccessBranch($branch), 403);

        try {
            return DB::transaction(fn (): Transaction => $this->ringUp($actor, $branch, $cart));
        } catch (InsufficientStockException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }
    }

    /**
     * What the sale would come to, without saving anything. The screen asks for this after every change,
     * so the cashier sees the same numbers the server will use.
     *
     * @param  array<string, mixed>  $cart  items and discount only
     * @return array{lines: list<array<string, string>>, subtotal: string, discount_total: string, tax_total: string, grand_total: string, discount_percent: string, needs_approval: bool, needs_reason: bool}
     */
    public function quote(User $actor, Branch $branch, array $cart): array
    {
        abort_unless($actor->can('pos.use') && $actor->canAccessBranch($branch), 403);

        $sales = $this->settings->group($branch->organization_id, 'sales');
        $items = $cart['items'] ?? [];
        $resolved = $items === [] ? [] : $this->resolveLines($actor, $items);
        $totals = $this->calculator->calculate(
            array_map(fn (array $l) => ['unit_price' => $l['unit_price'], 'quantity' => $l['quantity'], 'discount' => $l['discount']], $resolved),
            $this->discountInput($cart['discount'] ?? null),
            (string) $sales['tax_rate'],
            (bool) $sales['prices_tax_inclusive'],
        );

        $percent = $this->calculator->discountPercent($totals['discount_total'], $totals['subtotal']);
        $needsApproval = Money::of($totals['discount_total'])->isPositive()
            && bccomp(MovingAverage::num($percent), MovingAverage::num((string) $sales['cashier_max_discount_percent']), 2) > 0
            && ! $actor->can('discounts.override-limit');
        $repriced = collect($resolved)->contains(fn (array $l) => $l['catalog_price'] !== null && Money::of($l['unit_price'])->compare($l['catalog_price']) !== 0);

        return [
            ...$totals,
            'discount_percent' => $percent,
            'needs_approval' => $needsApproval,
            'needs_reason' => $needsApproval || $repriced,
        ];
    }

    /** @param  array<string, mixed>  $cart */
    private function ringUp(User $actor, Branch $branch, array $cart): Transaction
    {
        $org = $branch->organization_id;
        $sales = $this->settings->group($org, 'sales');

        $customer = ! empty($cart['customer_id']) ? Customer::query()->findOrFail((int) $cart['customer_id']) : null;
        $resolved = $this->resolveLines($actor, $cart['items'] ?? []);

        $orderDiscount = $this->discountInput($cart['discount'] ?? null);
        $totals = $this->calculator->calculate(
            array_map(fn (array $l) => ['unit_price' => $l['unit_price'], 'quantity' => $l['quantity'], 'discount' => $l['discount']], $resolved),
            $orderDiscount,
            (string) $sales['tax_rate'],
            (bool) $sales['prices_tax_inclusive'],
        );

        $authorizer = $this->authorizeDiscount($actor, $branch, $cart, $resolved, $orderDiscount, $totals, (string) $sales['cashier_max_discount_percent']);

        // Partial payment needs someone to chase, unless the shop allows it for walk-ins.
        $paymentLines = array_values(array_filter($cart['payments'] ?? [], fn (array $p) => Money::of((string) ($p['amount'] ?? '0'))->isPositive()));
        $paying = Money::sum(array_column($paymentLines, 'amount'));
        if ($paying->compare($totals['grand_total']) < 0 && $customer === null && ! $sales['allow_walk_in_partial_payment']) {
            throw ValidationException::withMessages(['payments' => __('A sale with no customer must be paid in full.')]);
        }
        if ($paymentLines !== [] && ! $actor->can('payments.accept')) {
            abort(403);
        }

        $drawer = $this->drawers->openFor($actor, $branch->id);

        $transaction = new Transaction;
        $transaction->forceFill([
            'organization_id' => $org,
            'branch_id' => $branch->id,
            'transaction_number' => $this->numbers->next(DocumentType::Transaction, $branch),
            'type' => $cart['type'] ?? $this->inferType($resolved),
            'status' => Transaction::COMPLETED,
            'customer_id' => $customer?->id,
            'cashier_id' => $actor->id,
            'cash_drawer_id' => $drawer?->id,
            'transacted_at' => now(),
            'subtotal' => $totals['subtotal'],
            'discount_total' => $totals['discount_total'],
            'tax_total' => $totals['tax_total'],
            'grand_total' => $totals['grand_total'],
            'amount_paid' => '0.00',
            'refunded_total' => '0.00',
            'returned_total' => '0.00',
            'balance' => $totals['grand_total'],
            'total_cost' => '0.00',
            'discount_reason' => filled($cart['reason'] ?? null) ? trim((string) $cart['reason']) : null,
            'discount_authorized_by' => $authorizer?->id,
            'notes' => $cart['notes'] ?? null,
            'customer_snapshot' => $customer ? $this->snapshots->customer($customer) : null,
            'branch_snapshot' => $this->snapshots->branch($branch),
            'business_snapshot' => $this->snapshots->business($branch),
        ])->save();

        $items = [];
        foreach ($resolved as $i => $line) {
            $calc = $totals['lines'][$i];
            $item = new TransactionItem;
            $item->forceFill([
                'organization_id' => $org,
                'branch_id' => $branch->id,
                'transaction_id' => $transaction->id,
                'item_type' => $line['type'],
                'product_id' => $line['product']?->id,
                'service_id' => $line['service']?->id,
                'package_id' => $line['package']?->id,
                'description' => $line['description'],
                'sku_snapshot' => $line['sku'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'unit_cost' => null,
                'discount_amount' => $calc['discount_amount'],
                'tax_rate' => $calc['tax_rate'],
                'tax_amount' => $calc['tax_amount'],
                'line_total' => $calc['line_total'],
            ])->save();
            $items[$i] = $item;
        }

        $this->takeStock($actor, $branch, $transaction, $resolved, $items, (bool) ($cart['allow_negative'] ?? false));

        $cost = Money::zero();
        foreach ($items as $item) {
            if ($item->unit_cost !== null) {
                $cost = $cost->add(Money::of(bcmul(MovingAverage::num((string) $item->unit_cost), MovingAverage::num($item->quantity), 6)));
            }
        }
        $transaction->forceFill(['total_cost' => (string) $cost])->save();

        foreach ($paymentLines as $i => $line) {
            $method = PaymentMethod::query()->find((int) $line['payment_method_id'])
                ?? throw ValidationException::withMessages(["payments.{$i}.payment_method_id" => __('Choose a payment method.')]);
            $this->payments->post($actor, $transaction, $method, (string) $line['amount'], $line['tendered'] ?? null, $line['reference_no'] ?? null, 'payment', "payments.{$i}.amount");
        }

        $this->audit->record('transaction.completed', $transaction, [], [
            'transaction_number' => $transaction->transaction_number, 'type' => $transaction->type, 'grand_total' => $transaction->grand_total,
            'discount_total' => $transaction->discount_total, 'amount_paid' => $transaction->amount_paid, 'lines' => count($items),
            'authorized_by' => $authorizer?->id,
        ], $transaction->discount_reason, branchId: $branch->id, actor: $actor);

        return $transaction->fresh(['items', 'payments']);
    }

    /**
     * Looks up every line, applies the catalog price (or a permitted override) and returns plain rows.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{type: string, product: Product|null, service: Service|null, package: ServicePackage|null, description: string, sku: string|null, quantity: int, unit_price: string, catalog_price: string|null, discount: array{mode: string, value: string}|null}>
     */
    private function resolveLines(User $actor, array $items): array
    {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => __('Add at least one item to the sale.')]);
        }

        $rows = [];
        foreach ($items as $i => $item) {
            $type = (string) $item['type'];
            $quantity = (int) $item['quantity'];
            $product = $service = $package = null;

            if ($type === 'product') {
                $product = Product::query()->where('is_active', true)->find((int) ($item['id'] ?? 0));
                $found = $product;
                $description = $product?->name;
                $sku = $product?->sku;
                $catalog = $product?->selling_price;
            } elseif ($type === 'service') {
                $service = Service::query()->where('is_active', true)->find((int) ($item['id'] ?? 0));
                $found = $service;
                $description = $service?->name;
                $sku = $service?->code;
                $catalog = $service?->standard_price;
            } elseif ($type === 'package') {
                $package = ServicePackage::query()->where('is_active', true)->find((int) ($item['id'] ?? 0));
                $found = $package;
                $description = $package?->name;
                $sku = $package?->code;
                $catalog = $package?->price;
            } else {
                // A free-text charge has no catalog price, so the person ringing it names the amount.
                $found = true;
                $description = trim((string) ($item['description'] ?? ''));
                $sku = null;
                $catalog = null;
                if ($description === '') {
                    throw ValidationException::withMessages(["items.{$i}.description" => __('Describe the charge.')]);
                }
            }

            if (! $found) {
                throw ValidationException::withMessages(["items.{$i}.id" => __('That item is not available.')]);
            }

            $catalogPrice = $catalog === null ? null : (string) Money::of((string) $catalog);
            $price = isset($item['unit_price']) && $item['unit_price'] !== '' ? (string) Money::of((string) $item['unit_price']) : $catalogPrice;
            if ($price === null) {
                throw ValidationException::withMessages(["items.{$i}.unit_price" => __('Enter the amount.')]);
            }
            if ($catalogPrice !== null && Money::of($price)->compare($catalogPrice) !== 0 && ! $actor->can('prices.override')) {
                throw ValidationException::withMessages(["items.{$i}.unit_price" => __('You cannot change the catalog price.')]);
            }
            if (! Money::of($price)->isPositive() && $catalogPrice !== '0.00') {
                throw ValidationException::withMessages(["items.{$i}.unit_price" => __('The price must be above zero.')]);
            }

            $rows[] = [
                'type' => $type, 'product' => $product, 'service' => $service, 'package' => $package,
                'description' => (string) $description, 'sku' => $sku, 'quantity' => $quantity,
                'unit_price' => $price, 'catalog_price' => $catalogPrice,
                'discount' => $this->discountInput($item['discount'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $input
     * @return array{mode: string, value: string}|null
     */
    private function discountInput(?array $input): ?array
    {
        if ($input === null || blank($input['value'] ?? null) || ! Money::of((string) $input['value'])->isPositive()) {
            return null;
        }

        return ['mode' => (string) ($input['mode'] ?? 'percent'), 'value' => (string) $input['value']];
    }

    /**
     * A discount needs discounts.apply. One over the cashier limit, or a changed price, needs a reason
     * and a person with discounts.override-limit to type their password.
     *
     * @param  array<string, mixed>  $cart
     * @param  list<array<string, mixed>>  $resolved
     * @param  array{mode: string, value: string}|null  $orderDiscount
     * @param  array{subtotal: string, discount_total: string}  $totals
     */
    private function authorizeDiscount(User $actor, Branch $branch, array $cart, array $resolved, ?array $orderDiscount, array $totals, string $limit): ?User
    {
        $discounted = Money::of($totals['discount_total'])->isPositive();
        if ($discounted && ! $actor->can('discounts.apply')) {
            throw ValidationException::withMessages(['discount' => __('You cannot give discounts.')]);
        }

        $overLimit = $discounted
            && bccomp(MovingAverage::num($this->calculator->discountPercent($totals['discount_total'], $totals['subtotal'])), MovingAverage::num($limit), 2) > 0
            && ! $actor->can('discounts.override-limit');
        $repriced = collect($resolved)->contains(fn (array $l) => $l['catalog_price'] !== null && Money::of($l['unit_price'])->compare($l['catalog_price']) !== 0);

        if (($overLimit || $repriced) && blank($cart['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => __('Give a reason for the discount or the changed price.')]);
        }

        if (! $overLimit) {
            return null;
        }

        $auth = $cart['authorizer'] ?? [];

        return $this->reauth->approver($actor, $auth['username'] ?? null, $auth['password'] ?? null, 'discounts.override-limit', $branch->id, 'authorizer');
    }

    /**
     * Takes the stock out for every product line, and for the products inside every package. Rows are
     * locked in ascending product id order so two sales cannot wait on each other.
     *
     * @param  list<array<string, mixed>>  $resolved
     * @param  array<int, TransactionItem>  $items
     */
    private function takeStock(User $actor, Branch $branch, Transaction $transaction, array $resolved, array $items, bool $allowNegative): void
    {
        $moves = [];
        foreach ($resolved as $i => $line) {
            if ($line['product'] !== null) {
                $moves[] = ['product' => $line['product'], 'quantity' => $line['quantity'], 'index' => $i];
            }
            if ($line['package'] !== null) {
                foreach ($line['package']->items()->whereNotNull('product_id')->get() as $component) {
                    $moves[] = ['product' => Product::query()->findOrFail($component->product_id), 'quantity' => $component->quantity * $line['quantity'], 'index' => $i];
                }
            }
        }
        usort($moves, fn (array $a, array $b) => [$a['product']->id, $a['index']] <=> [$b['product']->id, $b['index']]);

        $costs = [];
        foreach ($moves as $move) {
            $item = $items[$move['index']];
            $movement = $this->inventory->move(
                $actor, $branch, $move['product'], MovementType::Sale, -((int) $move['quantity']), $item, notes: $transaction->transaction_number, allowNegative: $allowNegative,
            );
            $costs[$move['index']] = bcadd($costs[$move['index']] ?? '0', bcmul(MovingAverage::num((string) $movement->unit_cost), MovingAverage::num($move['quantity']), 6), 6);
            if ($item->inventory_movement_id === null) {
                $item->forceFill(['inventory_movement_id' => $movement->id]);
            }
        }

        foreach ($costs as $index => $total) {
            // Cost per unit of the line: a product's average cost, or the sum of a package's parts.
            $items[$index]->forceFill(['unit_cost' => bcdiv(MovingAverage::num($total), MovingAverage::num($items[$index]->quantity), 4)])->save();
        }
        foreach ($items as $item) {
            if ($item->isDirty()) {
                $item->save();
            }
        }
    }

    /** @param  list<array<string, mixed>>  $resolved */
    private function inferType(array $resolved): string
    {
        // A free-text charge never decides the type on its own side of a sale.
        $types = array_values(array_diff(array_unique(array_column($resolved, 'type')), ['charge']));

        return match (true) {
            $types === [] => 'misc',
            in_array('package', $types, true) => 'package',
            ! in_array('product', $types, true) => 'service',
            collect($resolved)->every(fn (array $l) => $l['product'] === null || $l['product']->is_service_part) => 'parts_sale',
            default => 'accessories_sale',
        };
    }
}
