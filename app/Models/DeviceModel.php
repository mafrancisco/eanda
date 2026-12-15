<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceModel extends Model
{
    use BelongsToOrganization;

    protected $fillable = ['brand_id', 'name'];

    /** @return BelongsTo<DeviceBrand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(DeviceBrand::class, 'brand_id');
    }
}
