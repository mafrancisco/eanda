<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class BranchSetting extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    // Never filled from request input; set by services only.
    protected $fillable = ['organization_id', 'branch_id', 'key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
