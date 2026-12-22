<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\BranchSetting;
use App\Models\Organization;
use App\Models\OrganizationSetting;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Organization-level key/value settings with typed defaults, cached per
 * organization. Branch settings override selected organization keys.
 */
class SettingsService
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** Branch-level keys that override organization settings. */
    public const BRANCH_KEYS = ['receipt_footer', 'allow_negative_stock'];

    /** @return array<string, array<string, mixed>> */
    public static function defaults(): array
    {
        $hours = array_fill_keys(self::DAYS, ['open' => true, 'from' => '09:00', 'to' => '18:00']);
        $hours['sun']['open'] = false;

        return [
            'receipt' => [
                'header' => null,
                'footer' => 'Thank you for your business.',
                'paper_size' => '80mm',
                'show_logo' => true,
                'show_registration' => true,
                'terms' => null,
            ],
            'sales' => [
                'tax_label' => 'VAT',
                'tax_rate' => '0.00',
                'prices_tax_inclusive' => true,
                'cashier_max_discount_percent' => '10.00',
                'allow_walk_in_partial_payment' => false,
                // A drawer count this far off (either way) needs a note before it can be closed.
                'drawer_variance_tolerance' => '20.00',
                // A cashier may record an expense up to this amount. Larger ones need someone who can approve expenses.
                'cashier_expense_limit' => '500.00',
                // Managers are told when a closed drawer has waited this long for review.
                'drawer_unreconciled_hours' => '24',
                // A customer counts as active on the dashboard when they had a transaction this many days back.
                'active_customer_days' => '90',
            ],
            'purchasing' => [
                // Orders above this total need someone with purchase-orders.approve. Zero means every order does.
                'approval_threshold' => '0.00',
            ],
            'operations' => [
                'operating_hours' => $hours,
                'default_warranty_days' => 30,
                // Everyone in the branch hears about a warranty this many days before it ends. Zero turns the reminder off.
                'warranty_reminder_days' => 7,
                'warranty_coverage' => 'Repair workmanship and replaced parts for the repair listed on this job.',
                'warranty_conditions' => 'Void if the device shows physical or liquid damage, or was opened or repaired by anyone else after release.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function group(Organization|int $organization, string $group): array
    {
        return $this->all($organization)[$group] ?? [];
    }

    public function get(Organization|int $organization, string $key, mixed $default = null): mixed
    {
        return Arr::get($this->all($organization), $key, $default);
    }

    /** @return array<string, array<string, mixed>> */
    public function all(Organization|int $organization): array
    {
        $id = $organization instanceof Organization ? $organization->id : $organization;

        return Cache::rememberForever($this->cacheKey($id), function () use ($id) {
            $settings = self::defaults();
            OrganizationSetting::withoutGlobalScopes()->where('organization_id', $id)->get()
                ->each(function (OrganizationSetting $row) use (&$settings) {
                    if (array_key_exists($row->group, $settings) && array_key_exists($row->key, $settings[$row->group])) {
                        $settings[$row->group][$row->key] = $row->value;
                    }
                });

            return $settings;
        });
    }

    /**
     * Persist a group and write one audit entry with the changed keys.
     *
     * @param  array<string, mixed>  $values
     */
    public function update(Organization $organization, string $group, array $values): void
    {
        $known = self::defaults()[$group] ?? throw new \InvalidArgumentException("Unknown settings group [{$group}].");
        $current = $this->group($organization, $group);
        $values = array_intersect_key($values, $known);

        DB::transaction(function () use ($organization, $group, $values, $current) {
            foreach ($values as $key => $value) {
                OrganizationSetting::withoutGlobalScopes()->updateOrCreate(
                    ['organization_id' => $organization->id, 'group' => $group, 'key' => $key],
                    ['value' => $value],
                );
            }

            $changed = array_filter($values, fn ($v, $k) => ($current[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
            if ($changed !== []) {
                app(AuditLogger::class)->record(
                    "settings.{$group}.updated",
                    $organization,
                    array_intersect_key($current, $changed),
                    $changed,
                );
            }
        });

        Cache::forget($this->cacheKey($organization->id));
    }

    /** @return array<string, mixed> */
    public function branch(Branch $branch): array
    {
        $values = BranchSetting::withoutGlobalScopes()->where('branch_id', $branch->id)->pluck('value', 'key')->all();

        return array_merge(array_fill_keys(self::BRANCH_KEYS, null), array_intersect_key($values, array_flip(self::BRANCH_KEYS)));
    }

    /** @param array<string, mixed> $values */
    public function updateBranch(Branch $branch, array $values): void
    {
        $current = $this->branch($branch);
        $values = array_intersect_key($values, array_flip(self::BRANCH_KEYS));

        DB::transaction(function () use ($branch, $values, $current) {
            foreach ($values as $key => $value) {
                BranchSetting::withoutGlobalScopes()->updateOrCreate(
                    ['organization_id' => $branch->organization_id, 'branch_id' => $branch->id, 'key' => $key],
                    ['value' => $value],
                );
            }
            $changed = array_filter($values, fn ($v, $k) => ($current[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
            if ($changed !== []) {
                app(AuditLogger::class)->record('branch_settings.updated', $branch, array_intersect_key($current, $changed), $changed);
            }
        });
    }

    /** Effective receipt footer for a branch (branch override, then organization). */
    public function receiptFooter(Branch $branch): ?string
    {
        return $this->branch($branch)['receipt_footer'] ?: $this->get($branch->organization_id, 'receipt.footer');
    }

    private function cacheKey(int $organizationId): string
    {
        return "settings.organization.{$organizationId}";
    }
}
