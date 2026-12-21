<?php

use App\Services\SaleCalculator;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

it('keeps two decimals and rounds half away from zero', function () {
    expect((string) Money::of('10'))->toBe('10.00')
        ->and((string) Money::of('0.005'))->toBe('0.01')
        ->and((string) Money::of('0.004'))->toBe('0.00')
        ->and((string) Money::of('-0.005'))->toBe('-0.01')
        ->and((string) Money::of('19.99')->mul(3))->toBe('59.97')
        ->and((string) Money::of('0.10')->add('0.20'))->toBe('0.30')
        ->and((string) Money::of('100.00')->sub('0.01'))->toBe('99.99')
        ->and((string) Money::of('250.00')->percent('12'))->toBe('30.00')
        ->and((string) Money::of('33.33')->percent('15'))->toBe('5.00')
        ->and(Money::of('1.00')->compare('1'))->toBe(0)
        ->and(Money::zero()->isZero())->toBeTrue()
        ->and(Money::of('-1')->isNegative())->toBeTrue()
        ->and((string) Money::sum(['1.10', '2.20', Money::of('3.30')]))->toBe('6.60');
});

it('rejects anything that is not a number', function () {
    expect(fn () => Money::of('abc'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::of('1,000.00'))->toThrow(InvalidArgumentException::class);
});

it('splits an amount to the cent so the parts always add up', function (string $total, array $weights, array $expected) {
    $parts = Money::of($total)->allocate($weights);

    expect(array_map('strval', $parts))->toBe($expected)
        ->and((string) Money::sum($parts))->toBe((string) Money::of($total));
})->with([
    'even split' => ['10.00', ['1', '1'], ['5.00', '5.00']],
    'a cent left over goes to the first line' => ['0.10', ['1', '1', '1'], ['0.04', '0.03', '0.03']],
    'unequal weights' => ['100.00', ['100', '200', '700'], ['10.00', '20.00', '70.00']],
    'a zero weight gets nothing' => ['9.99', ['0', '5', '5'], ['0.00', '5.00', '4.99']],
    'one line takes it all' => ['7.77', ['3'], ['7.77']],
]);

it('refuses to split across nothing or negative weights', function () {
    expect(fn () => Money::of('5')->allocate(['0', '0']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::of('5')->allocate(['-1', '2']))->toThrow(InvalidArgumentException::class)
        ->and(Money::of('5')->allocate([]))->toBe([]);
});

it('adds tax on top when prices are exclusive', function () {
    $r = app(SaleCalculator::class)->calculate([['unit_price' => '100.00', 'quantity' => 3]], null, '12.00', false);

    expect($r['subtotal'])->toBe('300.00')->and($r['tax_total'])->toBe('36.00')->and($r['grand_total'])->toBe('336.00')
        ->and($r['lines'][0])->toMatchArray(['tax_rate' => '12.00', 'tax_amount' => '36.00', 'line_total' => '336.00']);
});

it('finds the tax already inside the price when prices are inclusive', function () {
    $r = app(SaleCalculator::class)->calculate([['unit_price' => '112.00', 'quantity' => 1], ['unit_price' => '50.00', 'quantity' => 2]], null, '12.00', true);

    // 112 / 1.12 = 100.00, so 12.00 of tax. 100 / 1.12 = 89.2857, so 89.29 net and 10.71 of tax.
    expect($r['lines'][0]['tax_amount'])->toBe('12.00')->and($r['lines'][1]['tax_amount'])->toBe('10.71')
        ->and($r['tax_total'])->toBe('22.71')->and($r['grand_total'])->toBe('212.00')->and($r['subtotal'])->toBe('212.00');
});

it('charges no tax at a zero rate', function () {
    $r = app(SaleCalculator::class)->calculate([['unit_price' => '80.00', 'quantity' => 2]], null, '0.00', true);

    expect($r['tax_total'])->toBe('0.00')->and($r['grand_total'])->toBe('160.00');
});

it('takes line discounts first, then spreads an order discount by what each line has left', function () {
    $r = app(SaleCalculator::class)->calculate([
        ['unit_price' => '100.00', 'quantity' => 1, 'discount' => ['mode' => 'percent', 'value' => '10']],
        ['unit_price' => '50.00', 'quantity' => 2, 'discount' => null],
    ], ['mode' => 'amount', 'value' => '19.00'], '0.00', true);

    // Lines hold 90.00 and 100.00 after their own discounts. 19.00 splits 9.00 and 10.00 (90 : 100 = 9.0 : 10.0).
    expect($r['lines'][0]['discount_amount'])->toBe('19.00')->and($r['lines'][1]['discount_amount'])->toBe('10.00')
        ->and($r['subtotal'])->toBe('200.00')->and($r['discount_total'])->toBe('29.00')->and($r['grand_total'])->toBe('171.00');
});

it('keeps every total equal to the sum of its rounded lines', function () {
    // Awkward cents everywhere: the invariants must still hold exactly.
    $r = app(SaleCalculator::class)->calculate([
        ['unit_price' => '19.99', 'quantity' => 3],
        ['unit_price' => '7.33', 'quantity' => 7, 'discount' => ['mode' => 'percent', 'value' => '7.5']],
        ['unit_price' => '0.99', 'quantity' => 13],
    ], ['mode' => 'percent', 'value' => '3.3'], '12.00', false);

    $lines = $r['lines'];
    expect($r['subtotal'])->toBe((string) Money::sum(array_column($lines, 'gross')))
        ->and($r['discount_total'])->toBe((string) Money::sum(array_column($lines, 'discount_amount')))
        ->and($r['tax_total'])->toBe((string) Money::sum(array_column($lines, 'tax_amount')))
        ->and($r['grand_total'])->toBe((string) Money::sum(array_column($lines, 'line_total')))
        ->and($r['grand_total'])->toBe((string) Money::of($r['subtotal'])->sub($r['discount_total'])->add($r['tax_total']));

    foreach ($lines as $line) {
        expect($line['line_total'])->toBe((string) Money::of($line['gross'])->sub($line['discount_amount'])->add($line['tax_amount']));
    }
});

it('rejects a discount bigger than what it applies to', function (array $line, ?array $order) {
    expect(fn () => app(SaleCalculator::class)->calculate([$line], $order, '0.00', true))->toThrow(ValidationException::class);
})->with([
    'line amount' => [['unit_price' => '10.00', 'quantity' => 1, 'discount' => ['mode' => 'amount', 'value' => '10.01']], null],
    'line percent over 100' => [['unit_price' => '10.00', 'quantity' => 1, 'discount' => ['mode' => 'percent', 'value' => '101']], null],
    'order amount' => [['unit_price' => '10.00', 'quantity' => 1], ['mode' => 'amount', 'value' => '10.01']],
    'unknown mode' => [['unit_price' => '10.00', 'quantity' => 1], ['mode' => 'free', 'value' => '5']],
]);

it('reports a discount as a percent of the subtotal', function () {
    $calc = app(SaleCalculator::class);

    expect($calc->discountPercent('15.00', '200.00'))->toBe('7.50')->and($calc->discountPercent('5.00', '0.00'))->toBe('0.00');
});
