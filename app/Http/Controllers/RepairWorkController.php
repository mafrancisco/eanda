<?php

namespace App\Http\Controllers;

use App\Actions\Repairs\AddRepairCharge;
use App\Actions\Repairs\AddRepairDiagnosis;
use App\Actions\Repairs\ApproveEstimateChange;
use App\Actions\Repairs\RemoveRepairCharge;
use App\Http\Requests\Repairs\ChargeRequest;
use App\Http\Requests\Repairs\DiagnosisRequest;
use App\Http\Requests\Repairs\EstimateApprovalRequest;
use App\Models\RepairJob;
use App\Models\RepairLabor;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Technician work on a job: diagnosis, charges and customer approval of the estimate. */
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

    public function approveEstimate(EstimateApprovalRequest $request, RepairJob $repair, ApproveEstimateChange $action): RedirectResponse
    {
        $action->handle($request->user(), $repair, $request->validated('note'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Customer approval recorded.')]);

        return back();
    }
}
