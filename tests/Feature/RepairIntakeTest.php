<?php

use App\Models\Customer;
use App\Models\Device;
use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use App\Models\RepairJob;
use App\Models\RepairPhoto;
use App\Models\RepairStatusHistory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    $this->s = scenario();
    $this->s->organization->update(['timezone' => 'UTC']);
    $this->payload = fn (array $o = []) => [
        'branch_id' => $this->s->a->id,
        'customer_mode' => 'new', 'new_customer_name' => 'Maria Santos', 'new_customer_phone' => '0917-123-4567',
        'device_mode' => 'new', 'brand_text' => 'samsung', 'model_text' => 'Galaxy A12', 'imei' => '356789012345678',
        'reported_problem' => 'Cracked screen, no touch', 'estimated_cost' => '1500.00', ...$o,
    ];
});

it('receives a device for a new customer in one step', function () {
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['device_passcode' => '4321', 'accessories_received' => 'Charger']))
        ->assertRedirect();

    $job = RepairJob::firstOrFail();
    expect($job->tracking_number)->toBe('AAA-RJ-'.now()->format('ymd').'-0001')
        ->and($job->status_code)->toBe('received')
        ->and($job->branch_id)->toBe($this->s->a->id)
        ->and($job->organization_id)->toBe($this->s->organization->id)
        ->and($job->received_by)->toBe($this->s->cashierA->id)
        ->and($job->estimated_cost)->toBe('1500.00')
        ->and($job->balance)->toBe('1500.00')
        ->and($job->down_payment)->toBe('0.00')
        ->and($job->warranty_days)->toBe(30)
        ->and($job->device_passcode)->toBe('4321')
        ->and($job->customer->full_name)->toBe('Maria Santos')
        ->and($job->customer->customer_code)->toBe('C-000001')
        ->and($job->customer_snapshot['full_name'])->toBe('Maria Santos')
        ->and($job->branch_snapshot['code'])->toBe('AAA')
        ->and($job->device->imei)->toBe('356789012345678');

    $history = RepairStatusHistory::where('repair_job_id', $job->id)->get();
    expect($history)->toHaveCount(1)
        ->and($history[0]->previous_status)->toBeNull()
        ->and($history[0]->new_status)->toBe('received')
        ->and($history[0]->changed_by)->toBe($this->s->cashierA->id);

    expect(DB::table('repair_jobs')->where('id', $job->id)->value('device_passcode'))->not->toContain('4321');
});

it('numbers jobs in sequence per branch', function () {
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)());
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['new_customer_phone' => '09189990000', 'confirm_duplicate' => true]));

    expect(RepairJob::orderBy('id')->pluck('tracking_number')->map(fn ($n) => substr($n, -4))->all())->toBe(['0001', '0002']);
});

it('links catalog brand and model when names match', function () {
    $brand = (new DeviceBrand(['name' => 'Samsung']))->forceFill(['organization_id' => $this->s->organization->id]);
    $brand->save();
    $model = (new DeviceModel(['brand_id' => $brand->id, 'name' => 'Galaxy A12']))->forceFill(['organization_id' => $this->s->organization->id]);
    $model->save();

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)());

    expect(Device::firstOrFail())->brand_id->toBe($brand->id)->model_id->toBe($model->id);
});

it('receives another device for an existing customer using a saved device', function () {
    $customer = Customer::factory()->create(['organization_id' => $this->s->organization->id]);
    $device = Device::factory()->create(['customer_id' => $customer->id]);

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)([
        'customer_mode' => 'existing', 'customer_id' => $customer->id, 'device_mode' => 'existing', 'device_id' => $device->id,
        'brand_text' => null, 'model_text' => null,
    ]))->assertSessionHasNoErrors();

    $job = RepairJob::firstOrFail();
    expect($job->customer_id)->toBe($customer->id)->and($job->device_id)->toBe($device->id)
        ->and(Device::count())->toBe(1)->and(Customer::count())->toBe(1);
});

it('rejects a device that belongs to another customer', function () {
    $customer = Customer::factory()->create(['organization_id' => $this->s->organization->id]);
    $other = Device::factory()->create();

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)([
        'customer_mode' => 'existing', 'customer_id' => $customer->id, 'device_mode' => 'existing', 'device_id' => $other->id,
    ]))->assertSessionHasErrors('device_id');
    expect(RepairJob::count())->toBe(0);
});

it('rejects a customer from another organization', function () {
    $foreign = Customer::factory()->create();

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['customer_mode' => 'existing', 'customer_id' => $foreign->id]))
        ->assertSessionHasErrors('customer_id');
});

it('warns about a duplicate phone for a new customer and saves when confirmed', function () {
    Customer::factory()->create(['organization_id' => $this->s->organization->id, 'phone_normalized' => '09171234567']);

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)())->assertSessionHasErrors('confirm_duplicate');
    expect(RepairJob::count())->toBe(0)->and(Customer::count())->toBe(1);

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['confirm_duplicate' => true]))->assertSessionHasNoErrors();
    expect(RepairJob::count())->toBe(1)->and(Customer::count())->toBe(2);
});

it('validates the required fields and formats', function () {
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['reported_problem' => '', 'brand_text' => '', 'imei' => '123', 'estimated_cost' => '-5', 'priority' => 'whenever']))
        ->assertSessionHasErrors(['reported_problem', 'brand_text', 'imei', 'estimated_cost', 'priority']);
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['new_customer_name' => '', 'new_customer_phone' => 'abc']))
        ->assertSessionHasErrors(['new_customer_name', 'new_customer_phone']);
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['estimated_completion_at' => now()->subDay()->toDateString()]))
        ->assertSessionHasErrors('estimated_completion_at');
    expect(RepairJob::count())->toBe(0);
});

it('stores intake photos privately as re-encoded images and enforces limits', function () {
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['photos' => [
        UploadedFile::fake()->image('front.jpg', 2400, 1800), UploadedFile::fake()->image('back.png'),
    ]]))->assertSessionHasNoErrors();

    $photos = RepairPhoto::all();
    expect($photos)->toHaveCount(2);
    foreach ($photos as $photo) {
        Storage::disk('local')->assertExists($photo->path);
        expect($photo->stage)->toBe('intake')->and($photo->path)->toStartWith("repairs/{$this->s->organization->id}/");
    }

    $eleven = array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.jpg"), range(1, 11));
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['photos' => $eleven]))->assertSessionHasErrors('photos');
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['photos' => [UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')]]))
        ->assertSessionHasErrors('photos.0');
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['photos' => [UploadedFile::fake()->image('big.jpg')->size(6000)]]))
        ->assertSessionHasErrors('photos.0');
    expect(RepairJob::count())->toBe(1);
});

it('rolls everything back when a photo cannot be processed', function () {
    $corrupt = UploadedFile::fake()->createWithContent('bad.png', "\x89PNG\r\n\x1a\n".str_repeat('x', 40));

    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['photos' => [$corrupt]]))
        ->assertSessionHasErrors('photos');

    expect(RepairJob::count())->toBe(0)->and(Customer::count())->toBe(0)->and(Device::count())->toBe(0)
        ->and(RepairStatusHistory::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('limits technician assignment to users with repairs.assign and to the branch', function () {
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['technician_id' => $this->s->technicianA->id]));
    expect(RepairJob::firstOrFail()->technician_id)->toBeNull();

    $this->actingAs($this->s->managerA)->post(route('repairs.store'), ($this->payload)(['technician_id' => $this->s->technicianA->id, 'new_customer_phone' => '09170000009']))
        ->assertSessionHasNoErrors();
    expect(RepairJob::latest('id')->firstOrFail()->technician_id)->toBe($this->s->technicianA->id);

    $this->actingAs($this->s->managerA)->post(route('repairs.store'), ($this->payload)(['technician_id' => $this->s->cashierA->id, 'new_customer_phone' => '09170000008']))
        ->assertSessionHasErrors('technician_id');
});

it('blocks receiving in a branch the user cannot access', function () {
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['branch_id' => $this->s->b->id]))
        ->assertSessionHasErrors('branch_id');
    expect(RepairJob::count())->toBe(0);

    $this->actingAs($this->s->owner)->post(route('repairs.store'), ($this->payload)(['branch_id' => $this->s->b->id]))->assertSessionHasNoErrors();
    expect(RepairJob::firstOrFail()->tracking_number)->toStartWith('BBB-RJ-');
});

it('applies the role matrix to intake', function () {
    $this->actingAs($this->s->technicianA)->get(route('repairs.create'))->assertForbidden();
    $this->actingAs($this->s->technicianA)->post(route('repairs.store'), ($this->payload)())->assertForbidden();
    $this->actingAs($this->s->inventoryA)->get(route('repairs.index'))->assertForbidden();
    $this->actingAs($this->s->technicianA)->getJson(route('repairs.customers', ['q' => 'ma']))->assertForbidden();
    $this->actingAs($this->s->cashierA)->getJson(route('repairs.customers', ['q' => 'ma']))->assertOk();
    expect(RepairJob::count())->toBe(0);
});

it('lets technicians see only their own jobs and branches stay isolated', function () {
    $mine = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id]);
    $unassigned = RepairJob::factory()->create(['branch_id' => $this->s->a->id]);
    $otherBranch = RepairJob::factory()->create(['branch_id' => $this->s->b->id]);

    $this->actingAs($this->s->technicianA)->get(route('repairs.index'))
        ->assertInertia(fn (Assert $p) => $p->has('jobs.data', 1)->where('jobs.data.0.id', $mine->id));
    $this->actingAs($this->s->technicianA)->get(route('repairs.show', $mine))->assertOk();
    $this->actingAs($this->s->technicianA)->get(route('repairs.show', $unassigned))->assertNotFound();

    $this->actingAs($this->s->cashierA)->get(route('repairs.index'))->assertInertia(fn (Assert $p) => $p->has('jobs.data', 2));
    $this->actingAs($this->s->cashierA)->get(route('repairs.show', $otherBranch))->assertNotFound();
    $this->actingAs($this->s->owner)->get(route('repairs.index'))->assertInertia(fn (Assert $p) => $p->has('jobs.data', 3));
});

it('never sends the passcode to the browser', function () {
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'device_passcode' => 'SECRET-9876']);

    $response = $this->actingAs($this->s->owner)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p->where('job.has_passcode', true)->missing('job.device_passcode'));
    expect($response->getContent())->not->toContain('SECRET-9876');

    $list = $this->actingAs($this->s->owner)->get(route('repairs.index'));
    expect($list->getContent())->not->toContain('SECRET-9876');
});

it('keeps the passcode out of the audit trail', function () {
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['device_passcode' => 'TOPSECRET']));

    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_job.created']);
    expect(DB::table('audit_logs')->where('event', 'repair_job.created')->value('new_values'))->not->toContain('TOPSECRET');
});

it('serves photos only to users who may view the job', function () {
    $this->actingAs($this->s->cashierA)->post(route('repairs.store'), ($this->payload)(['photos' => [UploadedFile::fake()->image('a.jpg')]]));
    $job = RepairJob::firstOrFail();
    $photo = RepairPhoto::firstOrFail();

    $this->actingAs($this->s->cashierA)->get(route('repairs.photos.show', [$job, $photo->id]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($this->s->cashierB)->get(route('repairs.photos.show', [$job, $photo->id]))->assertNotFound();
    $this->actingAs($this->s->technicianA)->get(route('repairs.photos.show', [$job, $photo->id]))->assertNotFound();
    auth()->logout();
    $this->get(route('repairs.photos.show', [$job, $photo->id]))->assertRedirect();
});

it('searches by tracking number, customer, phone, IMEI and model and filters by status', function () {
    $orgId = $this->s->organization->id;
    $customer = Customer::factory()->create(['organization_id' => $orgId, 'full_name' => 'Zed Zamora', 'phone_normalized' => '09175551234']);
    $device = Device::factory()->create(['customer_id' => $customer->id, 'imei' => '111122223333444', 'model_text' => 'Nova 9']);
    $target = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'customer_id' => $customer->id, 'device_id' => $device->id, 'tracking_number' => 'AAA-RJ-260101-0042', 'status_code' => 'in_progress']);
    // Fixed values, so random factory data can never match one of the search terms below.
    $otherCustomer = Customer::factory()->create(['organization_id' => $orgId, 'full_name' => 'Other Person', 'phone_normalized' => '09180000000']);
    $otherDevice = Device::factory()->create(['customer_id' => $otherCustomer->id, 'imei' => '999900001111222', 'serial_number' => 'OTHER-1', 'brand_text' => 'Acme', 'model_text' => 'Brick']);
    RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'customer_id' => $otherCustomer->id, 'device_id' => $otherDevice->id, 'tracking_number' => 'AAA-RJ-260101-0099']);

    foreach (['0042', 'Zamora', '917 555', '111122223333', 'Nova'] as $term) {
        $this->actingAs($this->s->owner)->get(route('repairs.index', ['search' => $term]))
            ->assertInertia(fn (Assert $p) => $p->has('jobs.data', 1)->where('jobs.data.0.id', $target->id));
    }
    $this->actingAs($this->s->owner)->get(route('repairs.index', ['status' => 'in_progress']))
        ->assertInertia(fn (Assert $p) => $p->has('jobs.data', 1));
    $this->actingAs($this->s->owner)->get(route('repairs.index', ['status' => 'bogus']))->assertSessionHasErrors('status');
});

it('finds customers and their devices for the intake picker without crossing organizations', function () {
    $mine = Customer::factory()->create(['organization_id' => $this->s->organization->id, 'full_name' => 'Pia Lopez']);
    Device::factory()->create(['customer_id' => $mine->id, 'model_text' => 'Y20']);
    Customer::factory()->create(['full_name' => 'Pia Foreign']);

    $this->actingAs($this->s->cashierA)->getJson(route('repairs.customers', ['q' => 'Pia']))
        ->assertOk()->assertJsonCount(1, 'customers')->assertJsonPath('customers.0.devices.0.name', fn ($n) => str_contains($n, 'Y20'));
    $this->actingAs($this->s->cashierA)->getJson(route('repairs.customers', ['q' => 'P']))->assertUnprocessable();
});
