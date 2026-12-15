<?php

namespace App\Http\Controllers;

use App\Services\BranchContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BranchSwitchController extends Controller
{
    public function __invoke(Request $request, BranchContext $context): RedirectResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer']]);

        $context->switch($request->user(), $data['branch_id'] ?? null);

        return back();
    }
}
