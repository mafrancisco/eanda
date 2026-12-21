<?php

namespace App\Services;

use App\Support\Money;
use App\Support\MovingAverage;
use Illuminate\Validation\ValidationException;

/**
 * Works out line totals, discounts and tax for a sale. Pure arithmetic, no database.
 *
 * Order: gross (price x quantity), then the line discount, then the order discount (split across
 * lines in proportion to what each line has left), then tax. With tax-inclusive prices the tax is
 * already inside the line total. With exclusive prices it is added on top.
 */
class SaleCalculator
{
    /**
     * @param  list<array{unit_price: string, quantity: int, discount?: array{mode: string, value: string}|null, tax_rate?: string|null}>  $lines
     * @param  array{mode: string, value: string}|null  $orderDiscount
     * @return array{lines: list<array{gross: string, discount_amount: string, tax_rate: string, tax_amount: string, line_total: string}>, subtotal: string, discount_total: string, tax_total: string, grand_total: string}
     */
    public function calculate(array $lines, ?array $orderDiscount, string $taxRate, bool $inclusive): array
    {
        $gross = [];
        $lineDiscount = [];
        foreach ($lines as $i => $line) {
            $gross[$i] = Money::of($line['unit_price'])->mul($line['quantity']);
            $lineDiscount[$i] = $this->discount($gross[$i], $line['discount'] ?? null, "items.{$i}.discount");
        }

        $remaining = array_map(fn (int $i) => $gross[$i]->sub($lineDiscount[$i]), array_keys($lines));
        $orderShares = array_fill(0, count($lines), Money::zero());
        if ($orderDiscount !== null && $lines !== []) {
            $pool = Money::sum($remaining);
            $total = $this->discount($pool, $orderDiscount, 'discount');
            if ($total->isPositive()) {
                $orderShares = $total->allocate($remaining);
            }
        }

        $out = [];
        foreach ($lines as $i => $line) {
            $discount = $lineDiscount[$i]->add($orderShares[$i]);
            $base = $gross[$i]->sub($discount);
            $rate = (string) ($line['tax_rate'] ?? $taxRate);
            $tax = $this->tax($base, $rate, $inclusive);

            $out[] = [
                'gross' => (string) $gross[$i],
                'discount_amount' => (string) $discount,
                'tax_rate' => $rate,
                'tax_amount' => (string) $tax,
                'line_total' => (string) ($inclusive ? $base : $base->add($tax)),
            ];
        }

        $subtotal = Money::sum(array_column($out, 'gross'));
        $discountTotal = Money::sum(array_column($out, 'discount_amount'));
        $taxTotal = Money::sum(array_column($out, 'tax_amount'));
        $grand = Money::sum(array_column($out, 'line_total'));

        return [
            'lines' => $out,
            'subtotal' => (string) $subtotal,
            'discount_total' => (string) $discountTotal,
            'tax_total' => (string) $taxTotal,
            'grand_total' => (string) $grand,
        ];
    }

    /** The discount as a percentage of the gross subtotal. Used to compare with the cashier limit. */
    public function discountPercent(string $discountTotal, string $subtotal): string
    {
        if (! Money::of($subtotal)->isPositive()) {
            return '0.00';
        }

        return bcdiv(bcmul(Money::of($discountTotal)->numeric(), '100', 8), Money::of($subtotal)->numeric(), 2);
    }

    /** @param  array{mode: string, value: string}|null  $discount */
    private function discount(Money $base, ?array $discount, string $field): Money
    {
        if ($discount === null || $discount['value'] === '' || ! Money::of($discount['value'])->isPositive()) {
            return Money::zero();
        }

        $amount = match ($discount['mode']) {
            'percent' => $this->percent($base, $discount['value'], $field),
            'amount' => Money::of($discount['value']),
            default => throw ValidationException::withMessages([$field => __('Choose a percent or an amount for the discount.')]),
        };

        if ($amount->compare($base) > 0) {
            throw ValidationException::withMessages([$field => __('A discount cannot be more than what it applies to.')]);
        }

        return $amount;
    }

    private function percent(Money $base, string $rate, string $field): Money
    {
        if (bccomp(MovingAverage::num($rate), '100', 2) > 0) {
            throw ValidationException::withMessages([$field => __('A percent discount cannot be more than 100.')]);
        }

        return $base->percent($rate);
    }

    private function tax(Money $base, string $rate, bool $inclusive): Money
    {
        if (bccomp(MovingAverage::num($rate), '0', 2) <= 0 || ! $base->isPositive()) {
            return Money::zero();
        }

        if (! $inclusive) {
            return $base->percent($rate);
        }

        // The price already holds the tax: tax = price - price / (1 + rate).
        $net = Money::of(bcdiv($base->numeric(), bcadd('1', bcdiv(MovingAverage::num($rate), '100', 8), 8), 8));

        return $base->sub($net);
    }
}
