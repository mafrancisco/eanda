<?php

namespace App\Models\Concerns;

use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Records create, update, delete and restore events in the audit trail.
 * Hidden attributes and attributes listed in $auditExclude are never logged.
 *
 * @mixin Model
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn (self $model) => $model->writeAudit('created', [], $model->auditableAttributes($model->getAttributes())));

        static::updated(function (self $model): void {
            $changes = $model->auditableAttributes($model->getChanges());
            if ($changes === []) {
                return;
            }
            $old = array_intersect_key($model->getOriginal(), $changes);
            $model->writeAudit('updated', $model->auditableAttributes($old), $changes);
        });

        static::deleted(fn (self $model) => $model->writeAudit('deleted', $model->auditableAttributes($model->getAttributes()), []));

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::registerModelEvent('restored', fn (self $model) => $model->writeAudit('restored', [], []));
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function auditableAttributes(array $attributes): array
    {
        $exclude = array_merge(
            $this->getHidden(),
            ['created_at', 'updated_at', 'remember_token', 'password'],
            property_exists($this, 'auditExclude') ? $this->auditExclude : [],
        );

        return array_diff_key($attributes, array_flip($exclude));
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    protected function writeAudit(string $action, array $old, array $new): void
    {
        $event = str(class_basename($this))->snake()->append('.', $action)->toString();

        app(AuditLogger::class)->record($event, $this, $old, $new);
    }
}
