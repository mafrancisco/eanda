<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Services\SettingsService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;

/**
 * Everything a printed receipt or invoice needs, built from the snapshots saved when the transaction
 * was made. Changing the business profile or the receipt texts later never alters a document already issued.
 */
final class ReceiptData
{
    /** @return array<string, mixed> */
    public static function for(Transaction $transaction): array
    {
        $transaction->loadMissing([
            'items', 'payments.method', 'refunds.method', 'cashier:id,name', 'branch', 'organization', 'void.authorizer:id,name',
        ]);

        $business = $transaction->business_snapshot ?: self::currentBusiness($transaction);
        $receipt = $business['receipt'] ?? [];
        $timezone = $business['timezone'] ?? $transaction->organization->timezone;
        $currency = $business['currency'] ?? 'PHP';
        $branch = $transaction->branch_snapshot ?: $transaction->branch->only(['name', 'phone', 'address']);
        $customer = $transaction->customer_snapshot;

        $money = fn (?string $amount): string => self::money($amount, $currency);
        $local = fn (?CarbonInterface $date, string $format) => $date?->copy()->setTimezone($timezone)->format($format);

        $logo = ($receipt['show_logo'] ?? true) && ! empty($business['logo_path']) && Storage::disk('public')->exists($business['logo_path'])
            ? Storage::disk('public')->url($business['logo_path'])
            : null;

        $inclusive = (bool) app(SettingsService::class)->get($transaction->organization_id, 'sales.prices_tax_inclusive', true);
        $refunded = Money::of((string) $transaction->refunded_total);

        return [
            'number' => $transaction->transaction_number,
            'barcode' => Code39::supports($transaction->transaction_number) ? Code39::svg($transaction->transaction_number) : '',
            'business' => $business,
            'receipt' => [
                'header' => $receipt['header'] ?? null,
                'footer' => $receipt['footer'] ?? null,
                'terms' => $receipt['terms'] ?? null,
                'show_registration' => (bool) ($receipt['show_registration'] ?? true),
            ],
            'logo_url' => $logo,
            'branch' => ['name' => $branch['name'] ?? null, 'phone' => $branch['phone'] ?? null, 'address' => $branch['address'] ?? null],
            'customer' => $customer ? [
                'full_name' => $customer['full_name'] ?? '',
                'phone' => $customer['phone'] ?? '',
                'address' => $customer['address'] ?? null,
            ] : null,
            'cashier' => $transaction->cashier->name,
            'date' => $local($transaction->transacted_at, 'M j, Y g:i A'),
            'voided' => $transaction->status === Transaction::VOIDED,
            'void' => $transaction->void ? [
                'reason' => $transaction->void->reason,
                'at' => $local($transaction->void->voided_at, 'M j, Y g:i A'),
            ] : null,
            'open' => $transaction->status === Transaction::OPEN,
            'items' => $transaction->items->map(fn (TransactionItem $i) => [
                'description' => $i->description,
                'sku' => $i->sku_snapshot,
                'quantity' => $i->quantity,
                'unit_price' => $money((string) $i->unit_price),
                'discount' => Money::of((string) $i->discount_amount)->isPositive() ? $money((string) $i->discount_amount) : null,
                'line_total' => $money((string) $i->line_total),
            ])->all(),
            'totals' => [
                'subtotal' => $money((string) $transaction->subtotal),
                'discount' => Money::of((string) $transaction->discount_total)->isPositive() ? $money((string) $transaction->discount_total) : null,
                'tax' => Money::of((string) $transaction->tax_total)->isPositive() ? $money((string) $transaction->tax_total) : null,
                'tax_included' => $inclusive,
                'grand_total' => $money((string) $transaction->grand_total),
                'paid' => $money((string) $transaction->amount_paid),
                'refunded' => $refunded->isPositive() ? $money((string) $refunded) : null,
                'balance' => $money((string) $transaction->balance),
                'owes' => Money::of((string) $transaction->balance)->isPositive() && $transaction->status !== Transaction::VOIDED,
            ],
            'discount_reason' => $transaction->discount_reason,
            'payments' => $transaction->payments->sortBy('id')->map(fn (Payment $p) => [
                'method' => $p->method->name,
                'amount' => $money((string) $p->amount),
                'reference' => $p->reference_no,
                'tendered' => $p->tendered !== null ? $money((string) $p->tendered) : null,
                'change' => $p->change_given !== null && Money::of((string) $p->change_given)->isPositive() ? $money((string) $p->change_given) : null,
                'reversed' => $p->status === Payment::REVERSED,
                'at' => $local($p->paid_at, 'M j, g:i A'),
            ])->values()->all(),
            'refunds' => $transaction->refunds->sortBy('id')->map(fn (Refund $r) => [
                'number' => $r->refund_number,
                'method' => $r->method->name,
                'amount' => $money((string) $r->amount),
                'at' => $local($r->refunded_at, 'M j, g:i A'),
            ])->values()->all(),
            'notes' => $transaction->notes,
            'reprints' => $transaction->reprint_count,
            'printed_before' => $transaction->first_printed_at !== null,
        ];
    }

    /** @return array<string, mixed> */
    private static function currentBusiness(Transaction $transaction): array
    {
        $organization = $transaction->organization;
        $settings = app(SettingsService::class);
        $receipt = $settings->group($organization, 'receipt');

        return [
            ...$organization->only(['name', 'legal_name', 'address', 'phone', 'email', 'currency', 'timezone', 'logo_path']),
            'registration' => (array) $organization->registration_info,
            'receipt' => [
                'header' => $receipt['header'] ?? null,
                'footer' => $settings->receiptFooter($transaction->branch),
                'terms' => $receipt['terms'] ?? null,
                'show_logo' => (bool) ($receipt['show_logo'] ?? true),
                'show_registration' => (bool) ($receipt['show_registration'] ?? true),
            ],
        ];
    }

    /** Display only. Never used for arithmetic. */
    private static function money(?string $amount, string $currency): string
    {
        $symbol = $currency === 'PHP' ? '₱' : $currency.' ';

        return $symbol.number_format((float) $amount, 2);
    }
}
