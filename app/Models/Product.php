<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use Auditable, BelongsToOrganization, HasFactory, SoftDeletes;

    protected $fillable = ['sku', 'barcode', 'name', 'category_id', 'brand', 'description', 'cost_price', 'selling_price', 'reorder_level', 'unit', 'image_path', 'supplier_id', 'is_serialized', 'is_service_part', 'is_active'];

    protected function casts(): array
    {
        return ['cost_price' => 'decimal:2', 'selling_price' => 'decimal:2', 'is_serialized' => 'boolean', 'is_service_part' => 'boolean', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<ProductCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    /** @return BelongsToMany<DeviceModel, $this> */
    public function compatibleModels(): BelongsToMany
    {
        return $this->belongsToMany(DeviceModel::class, 'product_compatibilities');
    }
}
