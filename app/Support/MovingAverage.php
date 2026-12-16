<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Moving weighted-average cost and half-up rounding on bcmath strings. Used by
 * InventoryService and by the reconcile command, so both always agree.
 */
final class MovingAverage
{
    public const COST_SCALE = 4;

    /**
     * Narrows a value to a numeric string for bcmath, and fails loudly on anything else.
     *
     * @return numeric-string
     */
    public static function num(string|int $value): string
    {
        $value = (string) $value;
        if (! is_numeric($value)) {
            throw new InvalidArgumentException("Not a number: {$value}");
        }

        return $value;
    }

    /** Average cost after `$quantity` units arrive at `$unitCost`. */
    public static function next(int $onHand, string $average, int $quantity, string $unitCost): string
    {
        // Nothing (or a negative balance) on hand: the new cost is the whole story.
        if ($onHand <= 0) {
            return self::round($unitCost, self::COST_SCALE);
        }

        $value = bcadd(
            bcmul(self::num($onHand), self::num($average), 8),
            bcmul(self::num($quantity), self::num($unitCost), 8),
            8,
        );

        return self::round(bcdiv($value, self::num($onHand + $quantity), 10), self::COST_SCALE);
    }

    /** Half away from zero, like the rest of the money code. */
    public static function round(string $value, int $scale): string
    {
        $half = self::num('0.'.str_repeat('0', $scale).'5');
        $value = self::num($value);

        return str_starts_with($value, '-')
            ? '-'.bcadd(self::num(ltrim($value, '-')), $half, $scale)
            : bcadd($value, $half, $scale);
    }
}
