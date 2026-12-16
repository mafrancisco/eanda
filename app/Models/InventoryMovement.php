<?php

namespace App\Models;

use App\Enums\MovementType;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * @property MovementType $movement_type
 * @property string $reference_type
 * @property int $reference_id
 *
 * One line of the append-only stock ledger. MySQL triggers reject UPDATE and DELETE. The model
 * refuses them too, so a mistake fails in PHP before it reaches the database.
 */
class InventoryMovement extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Stock movements cannot be changed. Write a reversing movement instead.'));
        static::deleting(fn () => throw new LogicException('Stock movements cannot be deleted. Write a reversing movement instead.'));
    }

    protected function casts(): array
    {
        return ['movement_type' => MovementType::class, 'quantity' => 'integer', 'balance_after' => 'integer'];
    }

    /** @return MorphTo<Model, $this> */
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
