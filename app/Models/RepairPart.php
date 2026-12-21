<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RepairPart extends Model
{
    use Auditable, BelongsToBranch, BelongsToOrganization;

    protected $fillable = ['branch_id', 'repair_job_id', 'product_id', 'quantity', 'unit_cost', 'unit_price', 'transaction_item_id', 'status', 'inventory_movement_id', 'recorded_by', 'reversed_by', 'reversal_reason'];

    protected function casts(): array
    {
        return ['unit_cost' => 'decimal:2', 'unit_price' => 'decimal:2', 'quantity' => 'integer'];
    }

    /** @return BelongsTo<RepairJob, $this> */
    public function repairJob(): BelongsTo
    {
        return $this->belongsTo(RepairJob::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
