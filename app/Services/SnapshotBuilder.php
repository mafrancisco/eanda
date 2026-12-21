<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Customer;

/**
 * Copies of the business, branch and customer details as they are today. Printed documents use the
 * copy, so later changes to the profile or the receipt settings never alter a document already issued.
 */
class SnapshotBuilder
{
    public function __construct(private readonly SettingsService $settings) {}

    /** @return array<string, mixed> */
    public function business(Branch $branch): array
    {
        $organization = $branch->organization;
        $receipt = $this->settings->group($organization, 'receipt');

        return [
            ...$organization->only(['name', 'legal_name', 'address', 'phone', 'email', 'currency', 'timezone', 'logo_path']),
            'registration' => (array) $organization->registration_info,
            'receipt' => [
                'header' => $receipt['header'] ?? null,
                'footer' => $this->settings->receiptFooter($branch),
                'terms' => $receipt['terms'] ?? null,
                'show_logo' => (bool) ($receipt['show_logo'] ?? true),
                'show_registration' => (bool) ($receipt['show_registration'] ?? true),
                'paper_size' => $receipt['paper_size'] ?? '80mm',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function branch(Branch $branch): array
    {
        return $branch->only(['id', 'code', 'name', 'address', 'phone']);
    }

    /** @return array<string, mixed> */
    public function customer(Customer $customer): array
    {
        return $customer->only(['id', 'customer_code', 'full_name', 'phone', 'email', 'address']);
    }
}
