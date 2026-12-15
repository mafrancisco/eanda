<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property string $name
 * @property string|null $logo_path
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

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }
}
