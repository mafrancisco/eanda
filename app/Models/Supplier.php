<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use Auditable, BelongsToOrganization, HasFactory, SoftDeletes;

    protected $fillable = ['code', 'name', 'contact_person', 'phone', 'email', 'address', 'payment_terms', 'notes', 'is_active'];

    /** @return HasMany<SupplierProduct, $this> */
    public function catalog(): HasMany
    {
        return $this->hasMany(SupplierProduct::class);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
