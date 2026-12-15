<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BranchRequest;
use App\Http\Requests\Admin\BranchStatusRequest;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BranchController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Branch::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
        ]);

        $branches = Branch::query()
            ->accessibleBy($request->user())
            ->with('manager:id,name')
            ->withCount(['users as active_staff_count' => fn ($q) => $q->where('users.is_active', true)])
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")->orWhere('address', 'like', "%{$s}%")))
            ->when(($filters['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Branch $b) => [
                'id' => $b->id,
                'code' => $b->code,
                'name' => $b->name,
                'address' => $b->address,
                'phone' => $b->phone,
                'manager' => $b->manager?->name,
                'active_staff_count' => $b->active_staff_count,
                'is_active' => $b->is_active,
                'can' => [
                    'edit' => $request->user()->can('updateSettings', $b),
                    'manage' => $request->user()->can('update', $b),
                ],
            ]);

        return Inertia::render('admin/branches/Index', [
            'branches' => $branches,
            'filters' => $filters,
            'can' => ['create' => $request->user()->can('create', Branch::class)],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', Branch::class);

        return Inertia::render('admin/branches/Form', [
            'branch' => null,
            'managers' => $this->managerOptions(),
            'defaultHours' => $this->settings->get($request->user()->organization_id, 'operations.operating_hours'),
            'canEditAll' => true,
        ]);
    }

    public function store(BranchRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $branch = DB::transaction(function () use ($data) {
            $branch = Branch::create(collect($data)->except('receipt_footer')->all());
            $this->attachManager($branch);
            $this->settings->updateBranch($branch, ['receipt_footer' => $data['receipt_footer'] ?? null]);

            return $branch;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch :name created.', ['name' => $branch->name])]);

        return to_route('admin.branches.index');
    }

    public function edit(Request $request, Branch $branch): Response
    {
        $this->authorize('updateSettings', $branch);

        return Inertia::render('admin/branches/Form', [
            'branch' => [
                ...$branch->only(['id', 'code', 'name', 'address', 'phone', 'email', 'manager_id', 'operating_hours', 'is_active']),
                'receipt_footer' => $this->settings->branch($branch)['receipt_footer'],
            ],
            'managers' => $this->managerOptions(),
            'defaultHours' => $this->settings->get($request->user()->organization_id, 'operations.operating_hours'),
            'canEditAll' => $request->user()->can('update', $branch),
        ]);
    }

    public function update(BranchRequest $request, Branch $branch): RedirectResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($branch, $data) {
            $branch->update(collect($data)->except('receipt_footer')->all());
            $this->attachManager($branch);
            $this->settings->updateBranch($branch, ['receipt_footer' => $data['receipt_footer'] ?? null]);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch saved.')]);

        return to_route('admin.branches.index');
    }

    public function status(BranchStatusRequest $request, Branch $branch, AuditLogger $audit): RedirectResponse
    {
        $active = $request->boolean('is_active');

        if (! $active && Branch::query()->active()->count() <= 1) {
            return back()->withErrors(['is_active' => __('At least one branch must stay active.')]);
        }

        DB::transaction(function () use ($branch, $active, $request, $audit) {
            $branch->forceFill(['is_active' => $active])->saveQuietly();
            $audit->record($active ? 'branch.activated' : 'branch.deactivated', $branch, reason: $request->input('reason'));
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => $active ? __('Branch activated.') : __('Branch deactivated.')]);

        return back();
    }

    /** A manager must be able to open the branch they manage. */
    private function attachManager(Branch $branch): void
    {
        if ($branch->manager_id) {
            $branch->users()->syncWithoutDetaching([$branch->manager_id]);
        }
    }

    /** @return array<int, array{id: int, name: string}> */
    private function managerOptions(): array
    {
        return User::query()->where('is_active', true)->role(RoleName::BranchManager->value)
            ->orderBy('name')->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all();
    }
}
