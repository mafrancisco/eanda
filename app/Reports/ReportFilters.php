<?php

namespace App\Reports;

use App\Enums\RepairStatus;
use App\Models\Organization;
use App\Models\User;
use App\Services\BranchContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The filters every dashboard and report shares: a date range, branches, transaction type, payment
 * method, staff member and repair status. Built once from the query string and validated on the
 * server. The branch list is always narrowed to the branches the user may see, so a report can never
 * widen it, and it is never empty.
 *
 * Dates are the business's local days. The database stores UTC, so every range is turned into UTC
 * bounds, and every "per day" grouping shifts by the business's UTC offset first.
 */
final readonly class ReportFilters
{
    /** The longest range a report may cover, so a careless filter cannot scan years of data. */
    public const MAX_DAYS = 1100;

    public const TYPES = ['repair', 'parts_sale', 'accessories_sale', 'service', 'package', 'misc'];

    /**
     * @param  list<int>  $branchIds
     */
    public function __construct(
        public int $organizationId,
        public string $timezone,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $branchIds,
        public ?string $type = null,
        public ?int $paymentMethodId = null,
        public ?int $staffId = null,
        public ?string $repairStatus = null,
        /** Set when the user may only see their own repair work (a technician). */
        public ?int $ownTechnicianId = null,
    ) {}

    /**
     * @param  CarbonImmutable|null  $defaultFrom  first day when the query string has none
     */
    public static function fromRequest(Request $request, User $user, ?CarbonImmutable $defaultFrom = null, ?int $forceBranchId = null): self
    {
        $organization = $user->organization;
        $timezone = $organization->timezone ?: 'UTC';
        $accessible = array_map('intval', $user->accessibleBranchIds());

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch' => ['nullable', 'integer', Rule::in($accessible)],
            'type' => ['nullable', Rule::in(self::TYPES)],
            'method' => ['nullable', 'integer', Rule::exists('payment_methods', 'id')->where('organization_id', $organization->id)],
            'staff' => ['nullable', 'integer', Rule::exists('users', 'id')->where('organization_id', $organization->id)],
            'status' => ['nullable', 'string', Rule::enum(RepairStatus::class)],
        ]);

        $today = CarbonImmutable::now($timezone)->startOfDay();
        $from = isset($data['from']) ? CarbonImmutable::createFromFormat('Y-m-d', $data['from'], $timezone)->startOfDay() : ($defaultFrom ?? $today->startOfMonth());
        $to = isset($data['to']) ? CarbonImmutable::createFromFormat('Y-m-d', $data['to'], $timezone)->startOfDay() : $today;

        if ($to->lessThan($from)) {
            throw ValidationException::withMessages(['to' => __('The end date must be on or after the start date.')]);
        }
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => __('Choose a range of at most :days days.', ['days' => self::MAX_DAYS])]);
        }

        // One branch when asked for (or forced by a branch dashboard), otherwise the branch the user is working in, otherwise all of theirs.
        $branch = $forceBranchId ?? (isset($data['branch']) ? (int) $data['branch'] : app(BranchContext::class)->currentId($user));
        $branchIds = $branch !== null ? array_values(array_intersect([$branch], $accessible)) : $accessible;
        abort_if($branchIds === [], 404);

        return new self(
            organizationId: $organization->id,
            timezone: $timezone,
            from: $from,
            to: $to,
            branchIds: array_map('intval', $branchIds),
            type: $data['type'] ?? null,
            paymentMethodId: isset($data['method']) ? (int) $data['method'] : null,
            staffId: isset($data['staff']) ? (int) $data['staff'] : null,
            repairStatus: $data['status'] ?? null,
            ownTechnicianId: $user->can('repairs.view-all') ? null : $user->id,
        );
    }

    /**
     * For dashboards and tests that build filters without a request.
     *
     * @param  list<int>  $branchIds
     */
    public static function for(Organization $organization, array $branchIds, CarbonImmutable $from, CarbonImmutable $to): self
    {
        return new self($organization->id, $organization->timezone ?: 'UTC', $from->startOfDay(), $to->startOfDay(), array_map('intval', $branchIds));
    }

    /** A copy with other dates, keeping every other filter. */
    public function between(CarbonImmutable $from, CarbonImmutable $to): self
    {
        return new self($this->organizationId, $this->timezone, $from->startOfDay(), $to->startOfDay(), $this->branchIds, $this->type, $this->paymentMethodId, $this->staffId, $this->repairStatus, $this->ownTechnicianId);
    }

    /** A copy scoped to one branch. */
    public function onlyBranch(int $branchId): self
    {
        return new self($this->organizationId, $this->timezone, $this->from, $this->to, [$branchId], $this->type, $this->paymentMethodId, $this->staffId, $this->repairStatus, $this->ownTechnicianId);
    }

    /** First instant of the range, in UTC, for comparing with stored timestamps. */
    public function startUtc(): string
    {
        return $this->from->startOfDay()->utc()->format('Y-m-d H:i:s');
    }

    /** First instant after the range, in UTC. */
    public function endUtc(): string
    {
        return $this->to->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s');
    }

    /** Minutes to add to a UTC timestamp to get the business's local time. */
    public function offsetMinutes(): int
    {
        return (int) round($this->from->getOffset() / 60);
    }

    /** Restricts a query to the organization, the branches and the date range on a timestamp column. */
    public function scope(Builder $query, string $alias, ?string $dateColumn = null): Builder
    {
        $query->where("{$alias}.organization_id", $this->organizationId)->whereIn("{$alias}.branch_id", $this->branchIds);

        if ($dateColumn !== null) {
            $query->where("{$alias}.{$dateColumn}", '>=', $this->startUtc())->where("{$alias}.{$dateColumn}", '<', $this->endUtc());
        }

        return $query;
    }

    /**
     * The filters as a query string, for links and exports that must repeat them.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        return array_filter([
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'branch' => count($this->branchIds) === 1 ? (string) $this->branchIds[0] : null,
            'type' => $this->type,
            'method' => $this->paymentMethodId !== null ? (string) $this->paymentMethodId : null,
            'staff' => $this->staffId !== null ? (string) $this->staffId : null,
            'status' => $this->repairStatus,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Everything needed to rebuild these filters later, for an export that runs on the queue.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'organization_id' => $this->organizationId, 'timezone' => $this->timezone,
            'from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d'), 'branch_ids' => $this->branchIds,
            'type' => $this->type, 'payment_method_id' => $this->paymentMethodId, 'staff_id' => $this->staffId,
            'repair_status' => $this->repairStatus, 'own_technician_id' => $this->ownTechnicianId,
        ];
    }

    /**
     * Rebuilds filters saved with toArray(). The branches are narrowed again to what the user may see now,
     * in case their access changed while the export waited.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, User $user): self
    {
        $timezone = (string) $data['timezone'];
        $allowed = array_map('intval', $user->accessibleBranchIds());
        $branchIds = array_values(array_intersect(array_map('intval', (array) $data['branch_ids']), $allowed));
        abort_if($branchIds === [] || (int) $data['organization_id'] !== $user->organization_id, 403);

        return new self(
            organizationId: (int) $data['organization_id'],
            timezone: $timezone,
            from: CarbonImmutable::createFromFormat('Y-m-d', (string) $data['from'], $timezone)->startOfDay(),
            to: CarbonImmutable::createFromFormat('Y-m-d', (string) $data['to'], $timezone)->startOfDay(),
            branchIds: $branchIds,
            type: $data['type'] ?? null,
            paymentMethodId: isset($data['payment_method_id']) ? (int) $data['payment_method_id'] : null,
            staffId: isset($data['staff_id']) ? (int) $data['staff_id'] : null,
            repairStatus: $data['repair_status'] ?? null,
            ownTechnicianId: $user->can('repairs.view-all') ? null : $user->id,
        );
    }

    /** Number of days the range covers, counting both ends. */
    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }
}
