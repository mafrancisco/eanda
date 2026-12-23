<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Mutex;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property string $name
 * @property string|null $logo_path
 * @property string|null $icon_path
 * @property array<string, string|null>|null $registration_info
 * @property string $currency
 * @property string $timezone
 * @property bool $is_active
 */
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'name', 'legal_name', 'address', 'phone', 'email', 'website',
        'registration_info', 'currency', 'timezone', 'is_active',
    ];

    protected static function booted(): void
    {
        // A new organization starts with the standard payment methods and expense categories.
        static::created(function (self $organization): void {
            Mutex::prepare(...Mutex::names('organization', $organization->id));
            $now = now();
            DB::table('payment_methods')->insert(array_map(
                fn (array $m) => [...$m, 'organization_id' => $organization->id, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                [
                    ['code' => 'cash', 'name' => 'Cash', 'type' => 'cash', 'requires_reference' => false, 'sort_order' => 1],
                    ['code' => 'gcash', 'name' => 'GCash', 'type' => 'ewallet', 'requires_reference' => true, 'sort_order' => 2],
                    ['code' => 'maya', 'name' => 'Maya', 'type' => 'ewallet', 'requires_reference' => true, 'sort_order' => 3],
                    ['code' => 'bank_transfer', 'name' => 'Bank transfer', 'type' => 'bank', 'requires_reference' => true, 'sort_order' => 4],
                ],
            ));
            DB::table('expense_categories')->insert(array_map(
                fn (string $name) => ['organization_id' => $organization->id, 'name' => $name, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['Rent', 'Utilities', 'Supplies', 'Salaries', 'Transport', 'Repairs and maintenance', 'Other'],
            ));
        });
    }

    protected function casts(): array
    {
        return [
            'registration_info' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<Branch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function iconUrl(): ?string
    {
        return $this->icon_path ? Storage::disk('public')->url($this->icon_path) : null;
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }
}
