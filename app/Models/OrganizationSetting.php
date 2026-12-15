<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class OrganizationSetting extends Model
{
    use BelongsToOrganization;

    // Never filled from request input; set by services only.
    protected $fillable = ['organization_id', 'group', 'key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
