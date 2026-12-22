<?php

use App\Enums\NotificationType;
use App\Models\RepairJob;
use App\Models\RepairWarranty;
use App\Services\NotificationPreferences;
use App\Services\SettingsService;
use App\Services\WarrantyService;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;

beforeEach(function () {
    $this->s = scenario();
    $this->warranty = function (string $endsOn, string $branch = 'a', string $status = 'active'): RepairWarranty {
        $job = RepairJob::factory()->create(['branch_id' => $this->s->{$branch}->id, 'status_code' => 'released']);
        $warranty = new RepairWarranty;
        $warranty->forceFill([
            'organization_id' => $job->organization_id, 'branch_id' => $job->branch_id, 'repair_job_id' => $job->id, 'device_id' => $job->device_id,
            'start_date' => now()->subDays(30)->toDateString(), 'end_date' => $endsOn, 'coverage' => 'Parts and labor', 'status' => $status,
        ])->save();

        return $warranty;
    };
    $this->today = CarbonImmutable::now('Asia/Manila');
});

it('reminds everyone in the branch once, a week before a warranty ends', function () {
    $soon = ($this->warranty)($this->today->addDays(5)->toDateString());
    ($this->warranty)($this->today->addDays(20)->toDateString());
    ($this->warranty)($this->today->subDay()->toDateString());
    ($this->warranty)($this->today->addDays(3)->toDateString(), status: 'voided');

    $this->artisan('warranty:remind')->expectsOutput('1 warranty reminder(s) sent.')->assertSuccessful();

    $notes = DatabaseNotification::query()->where('data->kind', NotificationType::WarrantyExpiring->value)->get();
    $people = $notes->pluck('notifiable_id')->sort()->values()->all();
    // Everyone who works in branch A, including the all-branch owner and super admin. Nobody from branch B only.
    $branchA = [$this->s->cashierA, $this->s->managerA, $this->s->technicianA, $this->s->inventoryA, $this->s->owner, $this->s->superAdmin];
    expect($people)->toBe(collect($branchA)->pluck('id')->sort()->values()->all())
        ->and($notes->first()->data['repair_job_id'])->toBe($soon->repair_job_id)
        ->and($soon->fresh()->reminder_sent_at)->not->toBeNull();

    // A second run sends nothing more.
    $this->artisan('warranty:remind')->expectsOutput('0 warranty reminder(s) sent.');
});

it('follows the reminder setting, the mute switch and a later extension', function () {
    $w = ($this->warranty)($this->today->addDays(2)->toDateString());
    app(SettingsService::class)->update($this->s->organization, 'operations', ['warranty_reminder_days' => 0]);
    $this->artisan('warranty:remind')->expectsOutput('0 warranty reminder(s) sent.');

    app(SettingsService::class)->update($this->s->organization, 'operations', ['warranty_reminder_days' => 7]);
    app(NotificationPreferences::class)->set($this->s->cashierA, NotificationType::WarrantyExpiring, $this->s->a->id, false);
    $this->artisan('warranty:remind')->expectsOutput('1 warranty reminder(s) sent.');
    expect($this->s->cashierA->notifications()->count())->toBe(0)->and($this->s->managerA->notifications()->count())->toBe(1);

    // Extending the warranty earns a fresh reminder before the new end date.
    app(WarrantyService::class)->extend($this->s->managerA, $w->fresh(), 3, 'Goodwill');
    expect($w->fresh()->reminder_sent_at)->toBeNull();
    $this->artisan('warranty:remind')->expectsOutput('1 warranty reminder(s) sent.');
});

it('lists every notification type on the preferences page', function () {
    $this->actingAs($this->s->managerA)->get(route('notification-preferences.edit'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('types', fn ($types) => collect($types)->pluck('value')->contains(NotificationType::WarrantyExpiring->value)));
});
