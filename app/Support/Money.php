<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * An amount of money with two decimals, held as a string and calculated with bcmath. Never a float.
 * Every operation rounds half away from zero to cents, so a total is always the sum of rounded parts.
 */
final readonly class Money implements \Stringable
{
    /** @param  string  $amount  already rounded to two decimals */
    private function __construct(private string $amount) {}

    /**
     * The amount as a numeric string, for bcmath.
     *
     * @return numeric-string
     */
    public function numeric(): string
    {
        return MovingAverage::num($this->amount);
    }

    public static function of(string|int|self $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return new self(MovingAverage::round(MovingAverage::num($value), 2));
    }

    public static function zero(): self
    {
        return new self('0.00');
    }

    /** @param  iterable<string|int|self>  $values */
    public static function sum(iterable $values): self
    {
        $total = self::zero();
        foreach ($values as $value) {
            $total = $total->add($value);
        }

        return $total;
    }

    public function add(string|int|self $other): self
    {
        return new self(bcadd($this->numeric(), self::of($other)->numeric(), 2));
    }

    public function sub(string|int|self $other): self
    {
        return new self(bcsub($this->numeric(), self::of($other)->numeric(), 2));
    }

    /** Multiplies by a quantity or rate, rounding to cents. */
    public function mul(string|int $factor): self
    {
        return new self(MovingAverage::round(bcmul($this->numeric(), MovingAverage::num($factor), 8), 2));
    }

    /** This amount times `$rate` percent. */
    public function percent(string|int $rate): self
    {
        return new self(MovingAverage::round(bcdiv(bcmul($this->numeric(), MovingAverage::num($rate), 8), '100', 8), 2));
    }

    /** The smaller of the two. */
    public function min(string|int|self $other): self
    {
        return $this->compare($other) <= 0 ? $this : self::of($other);
    }

    public function compare(string|int|self $other): int
    {
        return bccomp($this->numeric(), self::of($other)->numeric(), 2);
    }

    public function isZero(): bool
    {
        return $this->compare('0') === 0;
    }

    public function isPositive(): bool
    {
        return $this->compare('0') > 0;
    }

    public function isNegative(): bool
    {
        return $this->compare('0') < 0;
    }

    /**
     * Splits this amount in proportion to `$weights`, to the cent, so the parts add up to exactly
     * this amount. Leftover cents go to the largest remainders first.
     *
     * @param  list<string|int|self>  $weights
     * @return list<self>
     */
    public function allocate(array $weights): array
    {
        if ($weights === []) {
            return [];
        }

        $weights = array_map(fn ($w) => self::of($w)->numeric(), $weights);
        $totalWeight = '0';
        foreach ($weights as $w) {
            if (bccomp($w, '0', 2) < 0) {
                throw new InvalidArgumentException('Weights cannot be negative.');
            }
            $totalWeight = bcadd($totalWeight, $w, 2);
        }
        if (bccomp($totalWeight, '0', 2) === 0) {
            throw new InvalidArgumentException('Cannot split an amount across weights that add up to zero.');
        }

        $cents = (int) bcmul($this->numeric(), '100', 0);
        $shares = [];
        $remainders = [];
        $given = 0;
        foreach ($weights as $i => $w) {
            $exact = bcdiv(bcmul((string) $cents, $w, 8), $totalWeight, 8);
            $whole = (int) bcadd($exact, '0', 0);
            $shares[$i] = $whole;
            $remainders[$i] = bcsub($exact, (string) $whole, 8);
            $given += $whole;
        }

        // Hand out what is left, one cent each, to the biggest fractions. Ties go to the earlier line.
        $left = $cents - $given;
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => bccomp($remainders[$b], $remainders[$a], 8) ?: $a <=> $b);
        foreach (array_slice($order, 0, max(0, $left)) as $i) {
            $shares[$i]++;
        }

        return array_values(array_map(fn (int $c) => new self(bcdiv((string) $c, '100', 2)), $shares));
    }

    public function toString(): string
    {
        return $this->amount;
    }

    public function __toString(): string
    {
        return $this->amount;
    }
}
