<?php

namespace App\Http\Controllers\Admin;

use App\Enums\LoginStatus;
use App\Http\Controllers\Controller;
use App\Models\LoginHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LoginHistoryController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('login-history.view');
        $actor = $request->user();
        $timezone = $actor->organization->timezone;

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(LoginStatus::class)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        // Failed attempts for unknown usernames have no organization; only all-branch users see them.
        $query = $actor->canAccessAllBranches()
            ? LoginHistory::withoutGlobalScopes()->where(fn ($q) => $q
                ->where('organization_id', $actor->organization_id)->orWhereNull('organization_id'))
            : LoginHistory::query()->whereHas('user.branches', fn ($b) => $b->whereIn('branches.id', $actor->accessibleBranchIds()));

        $rows = $query
            ->with('user:id,name,username')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('username_attempted', 'like', "%{$s}%")->orWhere('ip_address', 'like', "%{$s}%")))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', Carbon::parse($d, $timezone)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', Carbon::parse($d, $timezone)->endOfDay()->utc()))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (LoginHistory $row) => [
                'id' => $row->id,
                'user' => $row->user?->name,
                'username' => $row->username_attempted,
                'status' => $row->status->value,
                'ip_address' => $row->ip_address,
                'user_agent' => $row->user_agent,
                'created_at' => $row->created_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/login-history/Index', [
            'rows' => $rows,
            'filters' => $filters,
            'statuses' => array_column(LoginStatus::cases(), 'value'),
        ]);
    }
}
