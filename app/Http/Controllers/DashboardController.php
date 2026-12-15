<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\User;
use App\Services\BranchContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 2 dashboard: staff and branch figures from the database.
 * Sales, repair and inventory widgets are added with their modules (Phase 5).
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, BranchContext $context): Response
    {
        $user = $request->user();
        $current = $context->current($user);
        $branchIds = $current ? [$current->id] : $user->accessibleBranchIds();

        $stats = null;
        if ($user->can('users.view') || $user->can('branches.view')) {
            $stats = [
                'active_branches' => Branch::query()->accessibleBy($user)->active()->count(),
                'active_staff' => User::query()->where('is_active', true)
                    ->whereHas('branches', fn ($q) => $q->whereIn('branches.id', $branchIds))->count(),
                'inactive_staff' => User::query()->where('is_active', false)
                    ->whereHas('branches', fn ($q) => $q->whereIn('branches.id', $branchIds))->count(),
            ];
        }

        $branches = Branch::query()->whereIn('id', $branchIds)->active()->with('manager:id,name')
            ->withCount(['users as active_staff_count' => fn ($q) => $q->where('users.is_active', true)])
            ->orderBy('name')->get()
            ->map(fn (Branch $b) => [
                'id' => $b->id, 'code' => $b->code, 'name' => $b->name,
                'manager' => $b->manager?->name, 'active_staff_count' => $b->active_staff_count,
            ]);

        return Inertia::render('Dashboard', [
            'role' => $user->getRoleNames()->first(),
            'currentBranch' => $current?->only(['id', 'code', 'name']),
            'stats' => $stats,
            'branches' => $branches,
            'lastLoginAt' => $user->last_login_at?->toIso8601String(),
        ]);
    }
}
