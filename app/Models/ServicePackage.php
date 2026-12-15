<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ServicePackage extends Model
{
    use Auditable, BelongsToOrganization, SoftDeletes;

    protected $fillable = ['code', 'name', 'price', 'is_active'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    /** @return HasMany<ServicePackageItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ServicePackageItem::class, 'package_id');
    }
}
