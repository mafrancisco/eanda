<?php

namespace App\Http\Controllers;

use App\Actions\Repairs\CreateWarrantyClaim;
use App\Models\Branch;
use App\Models\RepairWarranty;
use App\Services\AuditLogger;
use App\Services\BranchContext;
use App\Services\WarrantyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Routes are protected by the warranties.* permission middleware. */
class WarrantyController extends Controller
{
    public function __construct(
        private readonly WarrantyService $warranties,
        private readonly AuditLogger $audit,
        private readonly BranchContext $context,
    ) {}

    public function index(Request $request): Response
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $term = trim((string) $request->input('q', ''));
        $user = $request->user();
        $today = Carbon::today($user->organization->timezone)->toDateString();
        $searched = mb_strlen($term) >= 3;

        $results = $searched ? $this->warranties->lookup($term) : collect();

        if ($searched) {
            $this->audit->record('warranty.lookup', null, [], ['query' => $this->warranties->maskTerm($term), 'found' => $results->count()], actor: $user);
        }

        $canClaim = $user->can('repairs.create');

        return Inertia::render('warranties/Index', [
            'query' => $term,
            'searched' => $searched,
            'results' => $results->map(function (RepairWarranty $w) use ($today, $canClaim) {
                $state = $this->warranties->state($w, $today);
                $openClaim = $this->warranties->hasOpenClaim($w);

                return [
                    'id' => $w->id,
                    'state' => $state['state'],
                    'days_remaining' => $state['days_remaining'],
                    'start_date' => $w->start_date->toDateString(),
                    'end_date' => $w->end_date->toDateString(),
                    'coverage' => $w->coverage,
                    'conditions' => $w->conditions,
                    'voided_reason' => $w->voided_reason,
                    'job' => ['id' => $w->repair_job_id, 'tracking_number' => $w->repairJob->tracking_number, 'branch' => $w->repairJob->branch->name],
                    'customer' => $w->repairJob->customer->only(['full_name', 'phone']),
                    'device' => trim("{$w->device->brand_text} {$w->device->model_text}").($w->device->imei ? " ({$w->device->imei})" : ''),
                    'open_claim' => $openClaim,
                    'can_claim' => $canClaim && $state['state'] === 'covered' && ! $openClaim,
                ];
            })->values(),
            'branches' => $this->context->available($user)->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name])->values(),
            'currentBranchId' => $this->context->currentId($user),
            'can' => ['manage' => $user->can('warranties.manage')],
        ]);
    }

    public function claim(Request $request, RepairWarranty $warranty, CreateWarrantyClaim $action): RedirectResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $request->user()->organization_id)->where('is_active', true)],
            'reported_problem' => ['required', 'string', 'max:2000'],
            'device_condition' => ['nullable', 'string', 'max:2000'],
            'priority' => ['nullable', 'in:normal,urgent'],
        ]);

        $job = $action->handle($request->user(), $warranty, Branch::query()->findOrFail((int) $data['branch_id']), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Warranty claim :number opened.', ['number' => $job->tracking_number])]);

        return to_route('repairs.show', $job);
    }

    public function invalidate(Request $request, RepairWarranty $warranty): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->warranties->void($request->user(), $warranty, $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Warranty voided.')]);

        return back();
    }

    public function extend(Request $request, RepairWarranty $warranty): RedirectResponse
    {
        $data = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:3650'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->warranties->extend($request->user(), $warranty, (int) $data['days'], $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Warranty extended.')]);

        return back();
    }
}
