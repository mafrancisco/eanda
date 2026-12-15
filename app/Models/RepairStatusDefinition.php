<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class RepairStatusDefinition extends Model
{
    use BelongsToOrganization;

    protected $table = 'repair_statuses';

    public $timestamps = false;

    protected $fillable = ['code', 'label', 'color', 'sort_order', 'is_terminal', 'is_active'];

    protected function casts(): array
    {
        return ['is_terminal' => 'boolean', 'is_active' => 'boolean'];
    }
}
