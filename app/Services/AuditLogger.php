<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes append-only, hash-chained audit entries. Each row stores the hash
 * of the previous row in the same organization, so editing or removing a
 * row breaks the chain and is reported by `php artisan audit:verify`.
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function record(
        string $event,
        ?Model $auditable = null,
        array $old = [],
        array $new = [],
        ?string $reason = null,
        ?int $branchId = null,
        ?int $organizationId = null,
        ?User $actor = null,
    ): AuditLog {
        $actor ??= Auth::guard()->hasUser() ? Auth::guard()->user() : null;
        $organizationId ??= $this->resolveOrganizationId($auditable, $actor);
        $branchId ??= $this->resolveBranchId($auditable);

        return DB::transaction(function () use ($event, $auditable, $old, $new, $reason, $branchId, $organizationId, $actor) {
            // Serialize writers per organization so the chain has no forks.
            Organization::withoutGlobalScopes()->whereKey($organizationId)->lockForUpdate()->value('id');

            $prevHash = AuditLog::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->orderByDesc('id')
                ->value('row_hash');

            $attributes = [
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'user_id' => $actor?->getKey(),
                'event' => $event,
                'auditable_type' => $auditable?->getMorphClass(),
                'auditable_id' => $auditable?->getKey(),
                'old_values' => $old === [] ? null : self::normalize($old),
                'new_values' => $new === [] ? null : self::normalize($new),
                'reason' => $reason,
                'ip_address' => request()->ip(),
                'user_agent' => substr((string) request()->userAgent(), 0, 512) ?: null,
                'prev_hash' => $prevHash,
                'created_at' => Carbon::now('UTC')->format('Y-m-d H:i:s'),
            ];
            $attributes['row_hash'] = self::hash($attributes);

            $log = new AuditLog;
            $log->forceFill($attributes)->save();

            return $log;
        });
    }

    /**
     * Hash of the fields that make up an entry. Values are canonicalized so
     * the JSON round trip through MySQL produces the same digest.
     *
     * @param  array<string, mixed>  $row
     */
    public static function hash(array $row): string
    {
        $payload = [
            'organization_id' => (string) $row['organization_id'],
            'branch_id' => isset($row['branch_id']) ? (string) $row['branch_id'] : null,
            'user_id' => isset($row['user_id']) ? (string) $row['user_id'] : null,
            'event' => $row['event'],
            'auditable_type' => $row['auditable_type'] ?? null,
            'auditable_id' => isset($row['auditable_id']) ? (string) $row['auditable_id'] : null,
            'old_values' => self::canonical($row['old_values'] ?? null),
            'new_values' => self::canonical($row['new_values'] ?? null),
            'reason' => $row['reason'] ?? null,
            'prev_hash' => $row['prev_hash'] ?? null,
            'created_at' => (string) $row['created_at'],
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Scalars become strings so numeric formatting cannot drift.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function normalize(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $out[$key] = match (true) {
                is_array($value) => self::normalize($value),
                $value instanceof \DateTimeInterface => Carbon::instance($value)->utc()->format('Y-m-d H:i:s'),
                $value instanceof \BackedEnum => (string) $value->value,
                is_bool($value), $value === null => $value,
                is_object($value) && method_exists($value, '__toString') => (string) $value,
                is_object($value) => json_encode($value),
                default => (string) $value,
            };
        }

        return $out;
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (! is_array($value)) {
            return $value;
        }
        ksort($value);

        return array_map(fn ($v) => is_array($v) ? self::canonical($v) : $v, $value);
    }

    private function resolveOrganizationId(?Model $auditable, ?User $actor): int
    {
        $id = match (true) {
            $auditable instanceof Organization => $auditable->getKey(),
            $auditable !== null && $auditable->getAttribute('organization_id') !== null => $auditable->getAttribute('organization_id'),
            default => $actor?->organization_id,
        };

        if ($id === null) {
            throw new LogicException("Cannot determine organization for audit event [{$this->eventName($auditable)}].");
        }

        return (int) $id;
    }

    private function resolveBranchId(?Model $auditable): ?int
    {
        if ($auditable instanceof Branch) {
            return $auditable->getKey();
        }
        if ($auditable instanceof User) {
            // Staff events are visible to the managers of the user's primary branch.
            return $auditable->default_branch_id;
        }
        $branchId = $auditable?->getAttribute('branch_id');

        return $branchId === null ? null : (int) $branchId;
    }

    private function eventName(?Model $auditable): string
    {
        return $auditable ? $auditable::class : 'none';
    }
}
