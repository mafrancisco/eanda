<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $code
 * @property string $name
 * @property string $type
 * @property bool $requires_reference
 * @property bool $is_active
 */
class PaymentMethod extends Model
{
    use BelongsToOrganization;

    public const CASH = 'cash';

    protected $fillable = ['code', 'name', 'type', 'requires_reference', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['requires_reference' => 'boolean', 'is_active' => 'boolean'];
    }

    public function isCash(): bool
    {
        return $this->type === self::CASH;
    }
}
