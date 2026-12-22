<?php

namespace App\Http\Controllers;

use App\Enums\RepairStatus;
use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Reports\DashboardData;
use App\Reports\ReportDocument;
use App\Reports\ReportFilters;
use App\Services\BranchContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The landing page. Owners see the central dashboard, managers their branch dashboard, and everyone
 * else the view that fits their work: the till for cashiers, the job queue for technicians, stock
 * alerts for inventory staff. Every figure comes from DashboardData, which uses the report code.
 */
class DashboardController extends Controller
{
    public function __construct(private readonly DashboardData $data, private readonly BranchContext $context) {}

    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        if ($user->can('dashboard.central') || $user->can('dashboard.branch')) {
            return $this->overview($request, $user, null);
        }

        $branchId = $this->context->currentId($user) ?? ($user->accessibleBranchIds()[0] ?? null);
        $base = ['view' => 'role', 'role' => $user->getRoleNames()->first(), 'branch' => $branchId ? Branch::query()->find($branchId)?->only(['id', 'code', 'name']) : null];

        if ($user->can('repairs.work-status') && ! $user->can('pos.use')) {
            return Inertia::render('Dashboard', [...$base, 'view' => 'technician', 'technician' => $this->data->technician($user)]);
        }
        if ($user->can('inventory.receive') && ! $user->can('pos.use') && $branchId !== null) {
            $f = ReportFilters::for($user->organization, [$branchId], CarbonImmutable::now(), CarbonImmutable::now());

            return Inertia::render('Dashboard', [...$base, 'view' => 'inventory', 'inventory' => $this->data->inventory($user, $f)]);
        }
        if ($user->can('pos.use') && $branchId !== null) {
            return Inertia::render('Dashboard', [...$base, 'view' => 'cashier', 'cashier' => $this->data->cashier($user, $branchId)]);
        }

        return Inertia::render('Dashboard', [...$base, 'view' => 'basic']);
    }

    /** The same dashboard scoped to one branch, opened from a row of the branch overview. */
    public function branch(Request $request, Branch $branch): Response
    {
        $user = $request->user();
        abort_unless(($user->can('dashboard.central') || $user->can('dashboard.branch')) && $user->canAccessBranch($branch), 404);

        return $this->overview($request, $user, $branch->id);
    }

    private function overview(Request $request, User $user, ?int $branchId): Response
    {
        $central = $user->can('dashboard.central') && $branchId === null;
        $f = ReportFilters::fromRequest($request, $user, forceBranchId: $branchId);
        $branches = $user->organization->branches()->whereIn('id', $user->accessibleBranchIds())->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']);
        $overview = $this->data->branchOverview($f, $user);

        return Inertia::render('Dashboard', [
            'view' => 'overview',
            'scope' => $central ? 'central' : 'branch',
            'branch' => $branchId ? $branches->firstWhere('id', $branchId)?->only(['id', 'code', 'name']) : (count($f->branchIds) === 1 ? $branches->firstWhere('id', $f->branchIds[0])?->only(['id', 'code', 'name']) : null),
            'kpis' => $this->data->kpis($f, $user),
            'charts' => $this->data->charts($f, $user),
            'overview' => $overview,
            'performance' => array_map(fn (array $r) => ['label' => $r['name'], 'sales' => $r['sales'], 'collections' => $r['collections'], 'repairs' => $r['completed_repairs']], $overview),
            'queue' => $user->can('dashboard.branch') && ! $central ? $this->data->managerQueue($f) : [],
            'applied' => [...$f->query(), 'from' => $f->from->format('Y-m-d'), 'to' => $f->to->format('Y-m-d')],
            'options' => [
                'branches' => $branches->map(fn ($b) => ['value' => $b->id, 'label' => $b->name])->values(),
                'types' => array_map(fn (string $t) => ['value' => $t, 'label' => ReportDocument::typeLabel($t)], ReportFilters::TYPES),
                'methods' => PaymentMethod::query()->orderBy('sort_order')->get(['id', 'name'])->map(fn ($m) => ['value' => $m->id, 'label' => $m->name])->values(),
                'staff' => User::query()->whereHas('branches', fn ($q) => $q->whereIn('branches.id', $user->accessibleBranchIds()))->orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['value' => $u->id, 'label' => $u->name])->values(),
                'statuses' => array_map(fn (RepairStatus $s) => ['value' => $s->value, 'label' => $s->label()], RepairStatus::cases()),
            ],
            'branchLocked' => $branchId !== null,
            'can' => ['reports' => $user->can('reports.financial'), 'seeCost' => $user->can('products.view-cost')],
        ]);
    }
}
