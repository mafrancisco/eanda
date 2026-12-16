<?php

namespace App\Policies;

use App\Enums\RepairStatus;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Branch isolation comes from the BelongsToBranch scope (foreign branches give 404).
 * Users with repairs.view but not repairs.view-all see only jobs assigned to them.
 */
class RepairJobPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('repairs.view');
    }

    public function view(User $user, RepairJob $job): Response
    {
        if (! $user->can('repairs.view')) {
            return Response::deny();
        }

        if (! $user->can('repairs.view-all') && $job->technician_id !== $user->id) {
            return Response::denyAsNotFound();
        }

        return Response::allow();
    }

    /** Open jobs the user can see, with the given permission. */
    private function onOpenJob(User $user, RepairJob $job, string $permission): Response
    {
        $view = $this->view($user, $job);
        if ($view->denied()) {
            return $view;
        }
        if (! $user->can($permission)) {
            return Response::deny();
        }
        if (RepairStatus::from($job->status_code)->isTerminal()) {
            return Response::deny(__('This job is closed.'));
        }

        return Response::allow();
    }

    /** Hidden as "not found" when the job has no stored passcode. */
    public function viewPasscode(User $user, RepairJob $job): Response
    {
        $view = $this->view($user, $job);
        if ($view->denied()) {
            return $view;
        }
        if (! $user->can('repairs.view-device-credentials')) {
            return Response::deny();
        }

        return $job->device_passcode === null ? Response::denyAsNotFound() : Response::allow();
    }

    public function print(User $user, RepairJob $job): Response
    {
        $view = $this->view($user, $job);
        if ($view->denied()) {
            return $view;
        }

        return $user->can('repairs.print') ? Response::allow() : Response::deny();
    }

    public function diagnose(User $user, RepairJob $job): Response
    {
        return $this->onOpenJob($user, $job, 'repairs.diagnose');
    }

    public function recordCharges(User $user, RepairJob $job): Response
    {
        return $this->onOpenJob($user, $job, 'repairs.record-labor');
    }

    public function approveEstimate(User $user, RepairJob $job): Response
    {
        return $this->onOpenJob($user, $job, 'repairs.approve-estimate');
    }

    /**
     * Edit details after intake. Staff who cannot diagnose (cashiers) may only fix a job
     * while it is still Received. Technicians reach only their own jobs through view().
     */
    public function update(User $user, RepairJob $job): Response
    {
        $open = $this->onOpenJob($user, $job, 'repairs.update');
        if ($open->denied()) {
            return $open;
        }

        if (! $user->can('repairs.diagnose') && $job->status_code !== RepairStatus::Received->value) {
            return Response::deny(__('Details can only be edited before diagnosis starts.'));
        }

        return Response::allow();
    }

    public function create(User $user): bool
    {
        return $user->can('repairs.create');
    }
}
