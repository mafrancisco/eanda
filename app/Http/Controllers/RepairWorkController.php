<?php

namespace App\Http\Controllers;

use App\Actions\Repairs\AddRepairCharge;
use App\Actions\Repairs\AddRepairDiagnosis;
use App\Actions\Repairs\ApproveEstimateChange;
use App\Actions\Repairs\RecordRepairPart;
use App\Actions\Repairs\RemoveRepairCharge;
use App\Actions\Repairs\ReverseRepairPart;
use App\Http\Requests\Repairs\ChargeRequest;
use App\Http\Requests\Repairs\DiagnosisRequest;
use App\Http\Requests\Repairs\EstimateApprovalRequest;
use App\Http\Requests\Repairs\RepairPartRequest;
use App\Models\RepairJob;
use App\Models\RepairLabor;
use App\Models\RepairPart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Technician work on a job: diagnosis, charges, parts and customer approval of the estimate. */
class RepairWorkController extends Controller
{
    public function diagnose(DiagnosisRequest $request, RepairJob $repair, AddRepairDiagnosis $action): RedirectResponse
    {
        $action->handle($request->user(), $repair, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Diagnosis recorded.')]);

        return back();
    }

    public function addCharge(ChargeRequest $request, RepairJob $repair, AddRepairCharge $action): RedirectResponse
    {
        $action->handle($request->user(), $repair, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Charge added.')]);

        return back();
    }

    public function removeCharge(RepairJob $repair, int $charge, RemoveRepairCharge $action): RedirectResponse
    {
        $this->authorize('recordCharges', $repair);

        $action->handle($repair, RepairLabor::query()->where('repair_job_id', $repair->id)->findOrFail($charge));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Charge removed.')]);

        return back();
    }

    public function addPart(RepairPartRequest $request, RepairJob $repair, RecordRepairPart $action): RedirectResponse
    {
        /** @var array{product_id: int, quantity: int, unit_price?: string|null, allow_negative?: bool|null} $data */
        $data = $request->validated();
        $action->handle($request->user(), $repair, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Part recorded and taken from stock.')]);

        return back();
    }

    public function returnPart(Request $request, RepairJob $repair, int $part, ReverseRepairPart $action): RedirectResponse
    {
        $this->authorize('recordCharges', $repair);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $action->handle($request->user(), $repair, RepairPart::query()->where('repair_job_id', $repair->id)->findOrFail($part), $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Part returned to stock.')]);

        return back();
    }

    public function approveEstimate(EstimateApprovalRequest $request, RepairJob $repair, ApproveEstimateChange $action): RedirectResponse
    {
        $action->handle($request->user(), $repair, $request->validated('note'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Customer approval recorded.')]);

        return back();
    }
}
