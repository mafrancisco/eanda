<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\CashDrawerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Opening, closing and reconciling cash drawers. Each action checks its own permission in CashDrawerService. */
class CashDrawerController extends Controller
{
    public function __construct(private readonly CashDrawerService $drawers) {}

    public function open(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $request->user()->organization_id)->where('is_active', true)],
            'opening_balance' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
        ]);
        $branch = Branch::query()->whereKey($data['branch_id'])->firstOrFail();

        $this->drawers->open($request->user(), $branch, $data['opening_balance']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Drawer opened.')]);

        return back();
    }
}
