<?php

namespace App\Support;

/**
 * Normalizes Philippine mobile numbers so the same phone matches however it
 * was typed: +63 917 123 4567, 63917..., 917..., 0917-123-4567 all become 09171234567.
 * Other numbers keep their digits only.
 */
final class PhoneNumber
{
    public static function normalize(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '63') && strlen($digits) === 12) {
            return '0'.substr($digits, 2);
        }

        if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            return '0'.$digits;
        }

        return $digits;
    }
}
