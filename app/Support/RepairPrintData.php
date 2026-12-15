<?php

namespace App\Support;

use App\Models\RepairJob;
use App\Services\SettingsService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;

/**
 * Everything a printed service order or claim stub needs, built from the
 * snapshots saved when the device was received. Jobs without a snapshot
 * (created before snapshots existed) fall back to today's business details.
 * The passcode is never included.
 */
final class RepairPrintData
{
    public const DEFAULT_TERMS = 'The shop is not responsible for data loss. Devices not claimed within 30 days of the ready notice may be disposed of or sold to cover costs. Present this document when claiming the device.';

    /** @return array<string, mixed> */
    public static function for(RepairJob $job): array
    {
        $job->loadMissing(['customer', 'device', 'branch', 'receiver:id,name', 'originalJob:id,tracking_number', 'organization']);

        $business = $job->business_snapshot ?: self::currentBusiness($job);
        $receipt = $business['receipt'] ?? [];
        $timezone = $business['timezone'] ?? $job->organization->timezone;
        $customer = $job->customer_snapshot ?: $job->customer->only(['full_name', 'phone']);
        $branch = $job->branch_snapshot ?: $job->branch->only(['name', 'phone', 'address']);
        $currency = $business['currency'] ?? 'PHP';

        $money = fn (?string $amount): string => self::money($amount, $currency);
        $local = fn (?CarbonInterface $date, string $format) => $date?->copy()->setTimezone($timezone)->format($format);

        $logo = ($receipt['show_logo'] ?? true) && ! empty($business['logo_path']) && Storage::disk('public')->exists($business['logo_path'])
            ? Storage::disk('public')->url($business['logo_path'])
            : null;

        return [
            'tracking_number' => $job->tracking_number,
            'barcode' => Code39::supports($job->tracking_number) ? Code39::svg($job->tracking_number) : '',
            'business' => $business,
            'receipt' => [
                'header' => $receipt['header'] ?? null,
                'footer' => $receipt['footer'] ?? null,
                'show_registration' => (bool) ($receipt['show_registration'] ?? true),
            ],
            'logo_url' => $logo,
            'branch' => ['name' => $branch['name'] ?? null, 'phone' => $branch['phone'] ?? null, 'address' => $branch['address'] ?? null],
            'customer' => ['full_name' => $customer['full_name'] ?? '', 'phone' => $customer['phone'] ?? ''],
            'device' => [
                'name' => trim("{$job->device->brand_text} {$job->device->model_text}"),
                'color' => $job->device->color,
                'imei' => $job->device->imei,
                'serial_number' => $job->device->serial_number,
            ],
            'accessories' => $job->accessories_received,
            'has_passcode' => $job->device_passcode !== null,
            'reported_problem' => $job->reported_problem,
            'device_condition' => $job->device_condition,
            'physical_damage' => $job->physical_damage,
            'priority' => $job->priority,
            'received_at' => $local($job->received_at, 'M j, Y g:i A'),
            'received_by' => $job->receiver->name,
            'due' => $local($job->estimated_completion_at, 'M j, Y'),
            'claim_of' => $job->originalJob?->tracking_number,
            'warranty_days' => $job->warranty_days,
            'terms' => filled($receipt['terms'] ?? null) ? (string) $receipt['terms'] : self::DEFAULT_TERMS,
            'money' => [
                'estimate' => $money($job->estimated_cost),
                'down_payment' => $money($job->down_payment),
                'balance' => $money($job->balance),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function currentBusiness(RepairJob $job): array
    {
        $organization = $job->organization;
        $receipt = app(SettingsService::class)->group($organization, 'receipt');

        return [
            ...$organization->only(['name', 'legal_name', 'address', 'phone', 'email', 'currency', 'timezone', 'logo_path']),
            'registration' => (array) $organization->registration_info,
            'receipt' => [
                'header' => $receipt['header'] ?? null,
                'footer' => app(SettingsService::class)->receiptFooter($job->branch),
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
