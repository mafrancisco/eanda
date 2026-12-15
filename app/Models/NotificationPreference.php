<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property bool $enabled
 * @property int|null $branch_id
 */
class NotificationPreference extends Model
{
    protected $fillable = ['user_id', 'branch_id', 'type', 'channel', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
