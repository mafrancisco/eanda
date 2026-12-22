<?php

namespace App\Services;

use App\Contracts\CustomerNotifier;
use App\Enums\NotificationType;
use App\Enums\RepairStatus;
use App\Models\RepairJob;
use App\Models\RepairWarranty;
use App\Models\User;
use App\Notifications\RepairNotification;
use Illuminate\Support\Collection;

/**
 * Sends in-app notifications for repair events. It runs after the change is
 * saved and never lets a notification problem break the workflow.
 */
class RepairNotifier
{
    public function __construct(
        private readonly NotificationPreferences $preferences,
        private readonly CustomerNotifier $customers,
    ) {}

    public function assigned(RepairJob $job, User $actor): void
    {
        $this->safely(function () use ($job, $actor) {
            if ($job->technician_id === null) {
                return;
            }

            $technician = User::query()->where('is_active', true)->find($job->technician_id);
            if ($technician) {
                $this->send(collect([$technician]), $actor, $job, NotificationType::RepairAssigned,
                    __('Repair :number assigned to you', ['number' => $job->tracking_number]),
                    $this->summary($job),
                );
            }
        });
    }

    /** A device was received: tell the technician if one was chosen, and the customer through the hook. */
    public function received(RepairJob $job, User $actor): void
    {
        $this->assigned($job, $actor);
        $this->safely(fn () => $this->customers->notify($job, 'received'));
    }

    public function statusChanged(RepairJob $job, RepairStatus $from, RepairStatus $to, User $actor): void
    {
        $this->safely(function () use ($job, $from, $to, $actor) {
            $people = $this->people($job);

            if ($to === RepairStatus::ReadyForPickup) {
                $front = $this->branchStaffWith($job, 'repairs.release');
                $ready = $people->only([$job->received_by])->merge($front)->unique('id');
                $others = $people->reject(fn (User $u) => $ready->contains('id', $u->id));

                $this->send($ready, $actor, $job, NotificationType::RepairReady,
                    __('Repair :number is ready for pickup', ['number' => $job->tracking_number]),
                    $this->summary($job).' · '.__('balance :amount', ['amount' => $job->balance]),
                );
                $this->send($others, $actor, $job, NotificationType::RepairStatusChanged, $this->statusTitle($job, $from, $to), __('Changed by :name', ['name' => $actor->name]));
                $this->customers->notify($job, 'ready_for_pickup');

                return;
            }

            $this->send($people, $actor, $job, NotificationType::RepairStatusChanged, $this->statusTitle($job, $from, $to), __('Changed by :name', ['name' => $actor->name]));
            $this->customers->notify($job, 'status_changed');
        });
    }

    /** Front-desk staff of the branch hear that a warranty ends soon, so they can call the customer. */
    public function warrantyExpiring(RepairWarranty $warranty): void
    {
        $this->safely(function () use ($warranty) {
            $job = $warranty->repairJob;
            $recipients = User::query()->where('organization_id', $job->organization_id)->where('is_active', true)->permission('repairs.create')->get()
                ->filter(fn (User $u) => $u->canAccessBranch($job->branch_id));

            $title = __('Warranty for :number ends :date', ['number' => $job->tracking_number, 'date' => $warranty->end_date->format('M j')]);
            foreach ($recipients as $recipient) {
                if ($this->preferences->enabled($recipient, NotificationType::WarrantyExpiring, $job->branch_id)) {
                    $recipient->notify(new RepairNotification(NotificationType::WarrantyExpiring, $job->id, $job->branch_id, $job->tracking_number, $title, $this->summary($job)));
                }
            }
            $this->customers->notify($job, 'warranty_expiring');
        });
    }

    /**
     * People following the job: the assigned technician and the staff member who received it.
     *
     * @return Collection<int, User>
     */
    private function people(RepairJob $job): Collection
    {
        return User::query()->where('is_active', true)
            ->whereIn('id', array_filter([$job->technician_id, $job->received_by]))
            ->get()->keyBy('id');
    }

    /** @return Collection<int, User> Active staff of the job's branch holding the permission. */
    private function branchStaffWith(RepairJob $job, string $permission): Collection
    {
        return User::query()->where('is_active', true)
            ->permission($permission)
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $job->branch_id))
            ->get();
    }

    /** @param  Collection<int, User>  $recipients */
    private function send(Collection $recipients, User $actor, RepairJob $job, NotificationType $type, string $title, string $body): void
    {
        foreach ($recipients as $recipient) {
            if ($recipient->id === $actor->id || ! $this->preferences->enabled($recipient, $type, $job->branch_id)) {
                continue;
            }

            $recipient->notify(new RepairNotification($type, $job->id, $job->branch_id, $job->tracking_number, $title, $body));
        }
    }

    private function statusTitle(RepairJob $job, RepairStatus $from, RepairStatus $to): string
    {
        return __(':number: :from to :to', ['number' => $job->tracking_number, 'from' => $from->label(), 'to' => $to->label()]);
    }

    private function summary(RepairJob $job): string
    {
        $job->loadMissing(['customer:id,full_name', 'device:id,brand_text,model_text']);

        return trim("{$job->device->brand_text} {$job->device->model_text}").' · '.$job->customer->full_name;
    }

    private function safely(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
