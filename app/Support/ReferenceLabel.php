<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/** A short human label for the document behind a stock movement. */
final class ReferenceLabel
{
    /** Columns that hold a document number, in order of preference. */
    private const NUMBER_COLUMNS = ['receipt_number', 'transfer_number', 'adjustment_number', 'count_number', 'po_number', 'tracking_number'];

    public static function for(?Model $reference, string $fallbackType, int $fallbackId): string
    {
        if ($reference !== null) {
            foreach (self::NUMBER_COLUMNS as $column) {
                if (filled($reference->getAttribute($column))) {
                    return (string) $reference->getAttribute($column);
                }
            }
        }

        return class_basename($fallbackType)." #{$fallbackId}";
    }
}
