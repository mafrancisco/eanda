<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\NotificationPreference;
use App\Models\User;

/** Per user, type and branch switches. A branch setting beats the all-branches setting. Default is on. */
class NotificationPreferences
{
    public const CHANNEL = 'database';

    public function enabled(User $user, NotificationType $type, ?int $branchId): bool
    {
        $rows = NotificationPreference::query()
            ->where('user_id', $user->id)->where('type', $type->value)->where('channel', self::CHANNEL)
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($q) => $q->orWhere('branch_id', $branchId)))
            ->get();

        $specific = $branchId === null ? null : $rows->firstWhere('branch_id', $branchId);
        $general = $rows->firstWhere('branch_id', null);

        $row = $specific ?? $general;

        return $row === null ? true : $row->enabled;
    }

    /**
     * Effective on/off values for the settings screen.
     *
     * @param  array<int>  $branchIds
     * @return array<string, array<int|string, bool>> type => ['all' => bool, branchId => bool]
     */
    public function matrix(User $user, array $branchIds): array
    {
        $matrix = [];

        foreach (NotificationType::cases() as $type) {
            $matrix[$type->value] = ['all' => $this->enabled($user, $type, null)];
            foreach ($branchIds as $branchId) {
                $matrix[$type->value][(string) $branchId] = $this->enabled($user, $type, $branchId);
            }
        }

        return $matrix;
    }

    public function set(User $user, NotificationType $type, ?int $branchId, bool $enabled): void
    {
        NotificationPreference::query()->updateOrCreate(
            ['user_id' => $user->id, 'type' => $type->value, 'channel' => self::CHANNEL, 'branch_id' => $branchId],
            ['enabled' => $enabled],
        );
    }
}
