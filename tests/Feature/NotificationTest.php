<?php

use App\Contracts\CustomerNotifier;
use App\Enums\NotificationType;
use App\Models\RepairJob;
use App\Models\User;
use App\Services\NotificationPreferences;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    $this->s = scenario();
    $this->job = fn (array $o = []) => RepairJob::factory()->create([
        'branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id,
        'technician_id' => $this->s->technicianA->id, 'status_code' => 'for_quality_testing', ...$o,
    ]);
    $this->status = fn ($user, RepairJob $job, string $to, array $extra = []) => $this->actingAs($user)->patch(
        route('repairs.status', $job),
        ['status' => $to, 'from' => $job->fresh()->status_code, ...$extra],
    );
    $this->notes = fn (User $user, ?string $kind = null) => $user->fresh()->notifications()
        ->get()->filter(fn ($n) => $kind === null || $n->data['kind'] === $kind)->values();
});

// Assignment

it('notifies a technician when a job is assigned to them, but not the person who assigned it', function () {
    $job = ($this->job)(['technician_id' => null, 'status_code' => 'received']);

    $this->actingAs($this->s->managerA)->patch(route('repairs.assign', $job), ['technician_id' => $this->s->technicianA->id])->assertSessionHasNoErrors();

    $notes = ($this->notes)($this->s->technicianA);
    expect($notes)->toHaveCount(1)
        ->and($notes[0]->data['kind'])->toBe('repair.assigned')
        ->and($notes[0]->data['repair_job_id'])->toBe($job->id)
        ->and($notes[0]->data['title'])->toContain($job->tracking_number);
    expect(($this->notes)($this->s->managerA))->toHaveCount(0);
});

it('sends nothing when a technician is removed or the assignment does not change', function () {
    $job = ($this->job)(['status_code' => 'received']);

    $this->actingAs($this->s->managerA)->patch(route('repairs.assign', $job), ['technician_id' => $this->s->technicianA->id]);
    $this->actingAs($this->s->managerA)->patch(route('repairs.assign', $job), ['technician_id' => null]);

    expect(($this->notes)($this->s->technicianA))->toHaveCount(0);
});

it('notifies the chosen technician when a device is received', function () {
    $this->actingAs($this->s->managerA)->post(route('repairs.store'), [
        'branch_id' => $this->s->a->id, 'customer_mode' => 'new', 'new_customer_name' => 'Maria Santos', 'new_customer_phone' => '09171234567',
        'device_mode' => 'new', 'brand_text' => 'Samsung', 'model_text' => 'A12', 'reported_problem' => 'No power',
        'technician_id' => $this->s->technicianA->id,
    ])->assertSessionHasNoErrors();

    expect(($this->notes)($this->s->technicianA, 'repair.assigned'))->toHaveCount(1);

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), [
        'branch_id' => $this->s->a->id, 'customer_mode' => 'new', 'new_customer_name' => 'Juan Cruz', 'new_customer_phone' => '09181112222',
        'device_mode' => 'new', 'brand_text' => 'Oppo', 'model_text' => 'A5', 'reported_problem' => 'Dead',
    ]);
    expect(($this->notes)($this->s->technicianA))->toHaveCount(1);
});

// Status changes

it('notifies the receiving staff member when the technician moves the job', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);

    ($this->status)($this->s->technicianA, $job, 'for_quality_testing')->assertSessionHasNoErrors();

    $notes = ($this->notes)($this->s->cashierA);
    expect($notes)->toHaveCount(1)->and($notes[0]->data['kind'])->toBe('repair.status_changed')
        ->and($notes[0]->data['title'])->toContain('In Progress')->toContain('For Quality Testing')
        ->and($notes[0]->data['body'])->toContain($this->s->technicianA->name);
    expect(($this->notes)($this->s->technicianA))->toHaveCount(0);
});

it('notifies both the technician and the receiver when someone else moves the job', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);

    ($this->status)($this->s->managerA, $job, 'awaiting_parts');

    expect(($this->notes)($this->s->technicianA, 'repair.status_changed'))->toHaveCount(1)
        ->and(($this->notes)($this->s->cashierA, 'repair.status_changed'))->toHaveCount(1)
        ->and(($this->notes)($this->s->managerA))->toHaveCount(0);
});

it('sends one ready-for-pickup notice to the receiver and branch staff who can release', function () {
    $job = ($this->job)();

    ($this->status)($this->s->technicianA, $job, 'ready_for_pickup')->assertSessionHasNoErrors();

    foreach ([$this->s->cashierA, $this->s->managerA] as $user) {
        $notes = ($this->notes)($user);
        expect($notes)->toHaveCount(1)->and($notes[0]->data['kind'])->toBe('repair.ready');
    }
    expect(($this->notes)($this->s->cashierB))->toHaveCount(0)
        ->and(($this->notes)($this->s->managerB))->toHaveCount(0)
        ->and(($this->notes)($this->s->technicianA))->toHaveCount(0)
        ->and(($this->notes)($this->s->inventoryA))->toHaveCount(0);
});

it('tells the technician about a ready job when someone else marks it ready', function () {
    $job = ($this->job)();

    ($this->status)($this->s->managerA, $job, 'ready_for_pickup');

    expect(($this->notes)($this->s->technicianA))->toHaveCount(1)->and(($this->notes)($this->s->technicianA)[0]->data['kind'])->toBe('repair.status_changed')
        ->and(($this->notes)($this->s->cashierA)[0]->data['kind'])->toBe('repair.ready');
});

it('sends nothing for a refused status change', function () {
    $job = ($this->job)(['status_code' => 'received']);

    ($this->status)($this->s->managerA, $job, 'released', ['confirm_name' => 'x'])->assertSessionHasErrors('status');

    expect(DatabaseNotification::count())->toBe(0);
});

it('skips inactive users', function () {
    $this->s->cashierA->update(['is_active' => false]);
    $job = ($this->job)(['status_code' => 'in_progress']);

    ($this->status)($this->s->technicianA, $job, 'for_quality_testing');

    expect(DatabaseNotification::count())->toBe(0);
});

it('keeps the passcode out of notifications', function () {
    $job = ($this->job)(['device_passcode' => 'SECRET-7788']);

    ($this->status)($this->s->technicianA, $job, 'ready_for_pickup');

    expect(DatabaseNotification::count())->toBeGreaterThan(0);
    foreach (DatabaseNotification::all() as $note) {
        expect(json_encode($note->data))->not->toContain('SECRET-7788');
    }
});

// Preferences

it('respects a global mute and lets a branch setting override it', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);

    $this->actingAs($this->s->cashierA)->put(route('notification-preferences.update'), ['preferences' => [
        ['type' => 'repair.status_changed', 'branch_id' => null, 'enabled' => false],
    ]])->assertSessionHasNoErrors();
    ($this->status)($this->s->technicianA, $job, 'for_quality_testing');
    expect(($this->notes)($this->s->cashierA))->toHaveCount(0);

    $this->actingAs($this->s->cashierA)->put(route('notification-preferences.update'), ['preferences' => [
        ['type' => 'repair.status_changed', 'branch_id' => $this->s->a->id, 'enabled' => true],
    ]]);
    ($this->status)($this->s->technicianA, $job, 'in_progress', ['remarks' => 'Failed test']);
    expect(($this->notes)($this->s->cashierA))->toHaveCount(1);
});

it('lets a user mute one branch only', function () {
    $this->actingAs($this->s->owner)->put(route('notification-preferences.update'), ['preferences' => [
        ['type' => 'repair.ready', 'branch_id' => $this->s->a->id, 'enabled' => false],
    ]])->assertSessionHasNoErrors();

    $jobA = ($this->job)();
    ($this->status)($this->s->technicianA, $jobA, 'ready_for_pickup');
    $service = app(NotificationPreferences::class);

    expect($service->enabled($this->s->owner, NotificationType::RepairReady, $this->s->a->id))->toBeFalse()
        ->and($service->enabled($this->s->owner, NotificationType::RepairReady, $this->s->b->id))->toBeTrue()
        ->and($service->enabled($this->s->owner, NotificationType::RepairAssigned, $this->s->a->id))->toBeTrue();
});

it('shows and saves notification settings, rejecting other branches and unknown types', function () {
    $this->actingAs($this->s->cashierA)->get(route('notification-preferences.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('settings/Notifications')->has('types', count(NotificationType::cases()))->has('branches', 1)
            ->where('matrix', fn ($matrix) => $matrix['repair.ready']['all'] === true && $matrix['repair.ready'][(string) $this->s->a->id] === true));

    $this->actingAs($this->s->cashierA)->put(route('notification-preferences.update'), ['preferences' => [['type' => 'repair.ready', 'branch_id' => $this->s->b->id, 'enabled' => false]]])
        ->assertSessionHasErrors('preferences.0.branch_id');
    $this->actingAs($this->s->cashierA)->put(route('notification-preferences.update'), ['preferences' => [['type' => 'made.up', 'branch_id' => null, 'enabled' => false]]])
        ->assertSessionHasErrors('preferences.0.type');
    $this->actingAs($this->s->cashierA)->put(route('notification-preferences.update'), ['preferences' => []])->assertSessionHasErrors('preferences');
    expect(DB::table('notification_preferences')->count())->toBe(0);
});

it('stores one row per setting when saved repeatedly', function () {
    $body = ['preferences' => [['type' => 'repair.ready', 'branch_id' => null, 'enabled' => false]]];

    $this->actingAs($this->s->cashierA)->put(route('notification-preferences.update'), $body);
    $this->actingAs($this->s->cashierA)->put(route('notification-preferences.update'), $body);

    expect(DB::table('notification_preferences')->count())->toBe(1);
});

// Hooks and resilience

it('calls the customer notification hook for received, status and ready events', function () {
    $events = new ArrayObject;
    app()->bind(CustomerNotifier::class, fn () => new class($events) implements CustomerNotifier
    {
        public function __construct(private ArrayObject $events) {}

        public function notify(RepairJob $job, string $event): void
        {
            $this->events[] = $event;
        }
    });

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), [
        'branch_id' => $this->s->a->id, 'customer_mode' => 'new', 'new_customer_name' => 'Maria Santos', 'new_customer_phone' => '09171234567',
        'device_mode' => 'new', 'brand_text' => 'Samsung', 'model_text' => 'A12', 'reported_problem' => 'No power',
    ]);
    $job = ($this->job)(['status_code' => 'in_progress']);
    ($this->status)($this->s->technicianA, $job, 'for_quality_testing');
    ($this->status)($this->s->technicianA, $job, 'ready_for_pickup');

    expect($events->getArrayCopy())->toBe(['received', 'status_changed', 'ready_for_pickup']);
});

it('never lets a notification failure break the workflow', function () {
    app()->bind(CustomerNotifier::class, fn () => new class implements CustomerNotifier
    {
        public function notify(RepairJob $job, string $event): void
        {
            throw new RuntimeException('SMS gateway down');
        }
    });
    $job = ($this->job)(['status_code' => 'in_progress']);

    ($this->status)($this->s->technicianA, $job, 'for_quality_testing')->assertSessionHasNoErrors();

    expect($job->fresh()->status_code)->toBe('for_quality_testing');
});

// Notification center

it('lists only the user\'s own notifications and counts the unread ones', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);
    ($this->status)($this->s->technicianA, $job, 'for_quality_testing');
    ($this->status)($this->s->managerA, $job, 'ready_for_pickup');

    $this->actingAs($this->s->cashierA)->get(route('notifications.index'))
        ->assertInertia(fn (Assert $p) => $p->component('notifications/Index')->has('items.data', 2)->where('unread_count', 2));
    $this->actingAs($this->s->cashierB)->get(route('notifications.index'))
        ->assertInertia(fn (Assert $p) => $p->has('items.data', 0)->where('unread_count', 0));
});

it('shares the unread count and latest items with every page', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);
    ($this->status)($this->s->technicianA, $job, 'for_quality_testing');

    $this->actingAs($this->s->cashierA)->get(route('dashboard'))
        ->assertInertia(fn (Assert $p) => $p->where('notifications.unread_count', 1)->has('notifications.recent', 1)
            ->where('notifications.recent.0.url', route('repairs.show', $job, false))->where('notifications.recent.0.read', false));
});

it('marks a notification read and opens the job', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);
    ($this->status)($this->s->technicianA, $job, 'for_quality_testing');
    $note = ($this->notes)($this->s->cashierA)[0];

    $this->actingAs($this->s->cashierA)->patch(route('notifications.read', $note->id))->assertRedirect(route('repairs.show', $job));

    expect($note->fresh()->read_at)->not->toBeNull();
    $this->actingAs($this->s->cashierA)->get(route('notifications.index', ['unread' => 1]))->assertInertia(fn (Assert $p) => $p->has('items.data', 0));
});

it('does not let one user read another user\'s notification', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);
    ($this->status)($this->s->technicianA, $job, 'for_quality_testing');
    $note = ($this->notes)($this->s->cashierA)[0];

    $this->actingAs($this->s->managerA)->patch(route('notifications.read', $note->id))->assertNotFound();
    expect($note->fresh()->read_at)->toBeNull();
});

it('handles a notification whose job the user can no longer see', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);
    ($this->status)($this->s->managerA, $job, 'awaiting_parts');
    $note = ($this->notes)($this->s->technicianA)[0];
    $job->forceFill(['technician_id' => null])->save();

    $this->actingAs($this->s->technicianA)->from(route('notifications.index'))->patch(route('notifications.read', $note->id))
        ->assertRedirect(route('notifications.index'));
    expect($note->fresh()->read_at)->not->toBeNull();
});

it('marks everything read for the current user only', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);
    ($this->status)($this->s->managerA, $job, 'awaiting_parts');

    $this->actingAs($this->s->cashierA)->patch(route('notifications.read-all'))->assertRedirect();

    expect($this->s->cashierA->fresh()->unreadNotifications()->count())->toBe(0)
        ->and($this->s->technicianA->fresh()->unreadNotifications()->count())->toBe(1);
});

it('requires login', function () {
    $this->get(route('notifications.index'))->assertRedirect();
    $this->patch(route('notifications.read-all'))->assertRedirect();
    $this->get(route('notification-preferences.edit'))->assertRedirect();
});
