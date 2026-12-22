<?php

namespace Database\Seeders;

use App\Actions\Repairs\AddRepairCharge;
use App\Actions\Repairs\AddRepairDiagnosis;
use App\Actions\Repairs\AssignRepairTechnician;
use App\Actions\Repairs\ChangeRepairStatus;
use App\Actions\Repairs\CreateWarrantyClaim;
use App\Enums\RepairStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\RepairJob;
use App\Models\RepairWarranty;
use App\Models\Service;
use App\Models\User;
use App\Services\CustomerService;
use App\Services\RepairBilling;
use App\Services\RepairIntakeService;
use App\Services\WarrantyService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Seeders\Concerns\ControlsClock;
use Database\Seeders\Concerns\DemoTimeline;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;

/**
 * Demo customers and 36 repair jobs spread over four weeks, covering every status,
 * plus an overdue job, a pending re-approval, an expired, a voided and a missing
 * warranty, and a warranty claim. Everything goes through the same actions the
 * screens use, as the staff who would do each step, on a moving clock.
 * Needs DemoFoundationSeeder and DemoCatalogSeeder first.
 */
class DemoRepairSeeder extends Seeder
{
    use ControlsClock;

    private const DAYS = 28;

    /** Hours between steps, counted from the previous step. */
    private const STEP_HOURS = [
        'assign' => 1, 'to_diagnosis' => 0.5, 'diagnose' => 3, 'to_approval' => 0.5, 'approve' => 16, 'charge' => 2,
        'additional' => 0.5, 'estimate_change' => 8, 'to_parts' => 4, 'to_testing' => 8, 'to_ready' => 2,
        'pay' => 20, 'release' => 0.5, 'unrepairable' => 0.5, 'cancel' => 3,
    ];

    /** Who performs each step. A short-warranty release needs a manager. */
    private const ACTORS = [
        'assign' => 'manager', 'to_diagnosis' => 'cashier', 'diagnose' => 'tech', 'to_approval' => 'tech', 'approve' => 'tech',
        'charge' => 'tech', 'additional' => 'manager', 'estimate_change' => 'tech', 'to_parts' => 'tech', 'to_testing' => 'tech',
        'to_ready' => 'tech', 'pay' => 'cashier', 'release' => 'cashier', 'unrepairable' => 'tech', 'cancel' => 'cashier',
    ];

    private const CUSTOMERS = [
        'Maria Santos', 'Juan dela Cruz', 'Angelica Reyes', 'Roberto Garcia', 'Jasmine Bautista', 'Eduardo Mendoza',
        'Catherine Villanueva', 'Rafael Navarro', 'Patricia Aquino', 'Jerome Castillo', 'Lorna Domingo', 'Dennis Ramos',
        'Hazel Torres', 'Allan Pascual', 'Michelle Flores', 'Gerald Soriano', 'Rhea Manalo', 'Victor Ocampo',
        'Tessa Cabrera', 'Noel Fernandez', 'Camille Salazar', 'Ariel Lim', 'Beverly Tan', 'Francis Uy',
    ];

    private const DEVICES = [
        ['Samsung', 'Galaxy A15', 'Black'], ['Apple', 'iPhone 11', 'White'], ['Oppo', 'A57', 'Blue'], ['Xiaomi', 'Redmi Note 12', 'Gray'],
        ['Apple', 'iPhone 12', 'Blue'], ['Vivo', 'Y20', 'Green'], ['Samsung', 'Galaxy A54', 'Violet'], ['Realme', 'C55', 'Gold'],
        ['Apple', 'iPhone 13', 'Pink'], ['Infinix', 'Hot 30', 'Black'], ['Huawei', 'Nova 9', 'Silver'], ['Samsung', 'Galaxy A12', 'White'],
    ];

    /** problem, damage, services charged, diagnosis, work done */
    private const PROBLEMS = [
        ['Cracked screen, touch still works', 'Spider cracks across the display', ['SCR-REPL'], 'Display glass and digitizer damaged. LCD still shows an image.', 'Replace the screen assembly'],
        ['Battery drains within an hour', 'None', ['BAT-REPL'], 'Battery health is poor. Capacity far below rating.', 'Replace the battery'],
        ['Will not charge unless the cable is held', 'None', ['CHG-PORT'], 'Charging port is loose and the pins are worn.', 'Replace the charging port flex'],
        ['Fell in water yesterday, will not turn on', 'Water indicator is red', ['WTR-DMG'], 'Corrosion on the board near the connector.', 'Clean the board in an ultrasonic bath and test'],
        ['Stuck on the logo after an update', 'None', ['SW-FLASH'], 'Corrupt system partition after a failed update.', 'Reflash the firmware'],
        ['No sound from the speaker', 'Dust in the grille', ['SPK-REPL'], 'Speaker coil is open.', 'Replace the speaker'],
        ['Rear camera photos are blurry', 'Scratched lens cover', ['CAM-REPL'], 'Camera module focus motor is faulty.', 'Replace the camera module'],
        ['Power button does not respond', 'Worn button', ['BTN-REPL'], 'Button flex is torn.', 'Replace the button flex'],
        ['Forgot the pattern lock', 'None', ['SW-UNLK'], 'Device is locked by a screen pattern. Customer shows proof of purchase.', 'Remove the lock and keep user data'],
        ['Screen flickers and shows lines', 'Dented corner', ['SCR-REPL', 'SCR-PROT'], 'Display driver damaged after a drop.', 'Replace the screen assembly and fit a protector'],
        ['Gets very hot while charging', 'None', ['DIAG-STD', 'BAT-REPL'], 'Swollen battery found during inspection.', 'Replace the battery'],
        ['People cannot hear me on calls', 'None', ['SPK-REPL'], 'Microphone is clogged and partly failed.', 'Replace the microphone'],
        ['Needs files moved to a new phone', 'None', ['DATA-BKP'], 'Straightforward transfer of photos and contacts.', 'Back up and restore on the new device'],
    ];

    /**
     * target, branch code, day, problem index, flags.
     * Flags: urgent, passcode, additional, short_warranty, void, claim, overdue, reapproval, cancel_early, cancel_declined.
     */
    private const JOBS = [
        ['released', 'MNL', 1.0, 0, ['short_warranty']], ['released', 'QC', 2.0, 3, ['void']], ['released', 'MKT', 3.0, 1, ['passcode', 'claim']],
        ['released', 'MNL', 4.0, 2, ['additional']], ['released', 'QC', 6.0, 1, []], ['released', 'MKT', 7.5, 9, ['urgent']],
        ['released', 'MNL', 9.0, 6, ['passcode']], ['released', 'QC', 11.0, 12, []], ['released', 'MNL', 12.0, 8, []],
        ['unrepairable', 'MNL', 6.0, 3, ['passcode']], ['unrepairable', 'MKT', 10.0, 10, []],
        ['cancelled', 'QC', 5.0, 0, ['cancel_early']], ['cancelled', 'MNL', 13.0, 7, ['cancel_declined']], ['cancelled', 'MKT', 19.0, 8, []],
        ['ready_for_pickup', 'MNL', 14.0, 0, ['passcode']], ['ready_for_pickup', 'QC', 15.5, 5, []],
        ['ready_for_pickup', 'MKT', 16.0, 2, ['additional']], ['ready_for_pickup', 'MNL', 17.0, 11, []],
        ['for_quality_testing', 'QC', 18.0, 9, []], ['for_quality_testing', 'MKT', 19.0, 1, []],
        ['awaiting_parts', 'MNL', 17.5, 0, ['passcode']], ['awaiting_parts', 'QC', 20.0, 0, []],
        ['in_progress', 'MNL', 13.5, 2, ['overdue']], ['in_progress', 'QC', 19.5, 0, ['reapproval']], ['in_progress', 'MKT', 20.5, 1, []],
        ['in_progress', 'MNL', 21.0, 3, ['urgent']], ['in_progress', 'QC', 21.5, 6, ['passcode']],
        ['awaiting_approval', 'MKT', 22.0, 10, []], ['awaiting_approval', 'MNL', 22.5, 0, []], ['awaiting_approval', 'QC', 23.0, 3, []],
        ['for_diagnosis', 'MNL', 24.0, 5, []], ['for_diagnosis', 'QC', 24.5, 1, []], ['for_diagnosis', 'MKT', 25.0, 4, []],
        ['received', 'MNL', 26.0, 2, []], ['received', 'QC', 26.5, 9, ['urgent']], ['received', 'MKT', 27.0, 7, []],
    ];

    /** @var array<string, array{branch: Branch, cashier: User, manager: User, tech: User}> */
    private array $staff = [];

    /** @var list<Customer> */
    private array $customers = [];

    /** @var array<int, int> job index => repair job id */
    private array $jobIds = [];

    /** @var list<array{at: CarbonInterface, seq: int, run: \Closure}> */
    private array $events = [];

    private int $seq = 0;

    private CarbonInterface $base;

    private CarbonInterface $end;

    public function run(): void
    {
        // Inside the full demo the steps join the shared timeline, so they interleave with the sales and stock work.
        $timeline = app()->bound(DemoTimeline::class) ? app(DemoTimeline::class) : null;
        $ownsClock = $timeline === null && ! Carbon::hasTestNow();
        $this->base = match (true) {
            $timeline !== null => Carbon::instance($timeline->now)->subDays(self::DAYS)->startOfDay(),
            $ownsClock => now()->subDays(self::DAYS)->startOfDay(),
            default => now()->addDays(2)->startOfDay(),
        };
        $this->end = $this->base->copy()->addDays(self::DAYS - 1)->addHours(12);
        fake()->seed(2026);

        $this->loadStaff();
        $this->at($this->base->copy()->setTime(8, 0), fn () => $this->createCustomers());

        foreach (self::JOBS as $index => $spec) {
            $this->plan($index, $spec);
        }

        if ($timeline !== null) {
            foreach ($this->events as $event) {
                $timeline->at($event['at'], $event['run']);
            }

            return;
        }

        usort($this->events, fn (array $a, array $b) => [$a['at']->getTimestamp(), $a['seq']] <=> [$b['at']->getTimestamp(), $b['seq']]);

        foreach ($this->events as $event) {
            $this->setClock($event['at']);
            ($event['run'])();
        }

        Auth::guard()->forgetUser();
        if ($ownsClock) {
            $this->setClock(null);
        }
    }

    private function loadStaff(): void
    {
        foreach (Branch::query()->get() as $branch) {
            $code = strtolower($branch->code);
            $this->staff[$branch->code] = [
                'branch' => $branch,
                'cashier' => User::query()->where('username', "cashier.{$code}")->firstOrFail(),
                'manager' => User::query()->where('username', "manager.{$code}")->firstOrFail(),
                'tech' => User::query()->where('username', "tech.{$code}")->firstOrFail(),
            ];
        }
    }

    private function createCustomers(): void
    {
        $front = $this->staff['MNL']['cashier'];
        $this->actAs($front);

        foreach (self::CUSTOMERS as $i => $name) {
            $phone = '09'.fake()->randomElement(['17', '18', '27', '55', '66']).fake()->numerify('#######');
            $this->customers[] = app(CustomerService::class)->create([
                'full_name' => $name,
                'phone' => $phone,
                'email' => $i % 3 === 0 ? strtolower(str_replace(' ', '.', $name)).'@example.test' : null,
                'address' => $i % 4 === 0 ? fake()->streetAddress().', Metro Manila' : null,
            ], $front);
        }
    }

    /**
     * @param  array{0: string, 1: string, 2: float, 3: int, 4: list<string>}  $spec
     */
    private function plan(int $index, array $spec): void
    {
        [$target, $code, $day, $problemIndex, $flags] = $spec;
        $staff = $this->staff[$code];
        $problem = self::PROBLEMS[$problemIndex];
        // Open jobs are due in the next few days. Only the job flagged overdue is already late.
        $isOpen = ! in_array($target, ['released', 'unrepairable', 'cancelled'], true);
        $eta = match (true) {
            in_array('overdue', $flags, true) => $this->base->copy()->addDays((int) floor($day) + 2)->toDateString(),
            $isOpen => $this->end->copy()->addDays(1 + $index % 4)->toDateString(),
            default => $this->base->copy()->addDays((int) floor($day) + 3 + $index % 4)->toDateString(),
        };
        $start = $this->base->copy()->addDays((int) floor($day))->setTime(9, 0)->addMinutes(($index * 13) % 180 + (int) (($day - floor($day)) * 480));

        $this->at($start, function () use ($index, $staff, $problem, $flags, $eta) {
            $this->actAs($staff['cashier']);
            $device = self::DEVICES[$index % count(self::DEVICES)];
            $customer = $this->customers[$index % count($this->customers)];

            $job = app(RepairIntakeService::class)->receive($staff['cashier'], $staff['branch'], [
                'customer_mode' => 'existing', 'customer_id' => $customer->id,
                'device_mode' => 'new', 'brand_text' => $device[0], 'model_text' => $device[1], 'color' => $device[2],
                'imei' => fake()->numerify('35#############'),
                'reported_problem' => $problem[0], 'physical_damage' => $problem[1] === 'None' ? null : $problem[1],
                'device_condition' => 'Powers on', 'accessories_received' => $index % 2 === 0 ? 'Charger' : 'SIM tray',
                'device_passcode' => in_array('passcode', $flags, true) ? (string) fake()->numberBetween(1000, 9999) : null,
                'estimated_cost' => $this->quote($problem[2]),
                'estimated_completion_at' => $eta,
                'priority' => in_array('urgent', $flags, true) ? 'urgent' : 'normal',
            ]);
            $this->jobIds[$index] = $job->id;
        });

        $time = $start->copy();
        foreach ($this->path($target, $flags) as $step) {
            $time = $time->copy()->addMinutes((int) (self::STEP_HOURS[$step] * 60));
            $this->at($time, fn () => $this->perform($step, $index, $staff, $problem, $flags));
        }

        if (in_array('void', $flags, true)) {
            $this->at($time->copy()->addHours(48), function () use ($index, $staff) {
                $this->actAs($staff['manager']);
                $warranty = RepairWarranty::query()->where('repair_job_id', $this->jobIds[$index])->first();
                $warranty && app(WarrantyService::class)->void($staff['manager'], $warranty, 'Seal broken. Customer opened the device after release.');
            });
        }

        if (in_array('claim', $flags, true)) {
            $claimAt = $time->copy()->addHours(72);
            $this->at($claimAt, function () use ($index, $staff) {
                $this->actAs($staff['cashier']);
                $warranty = RepairWarranty::query()->where('repair_job_id', $this->jobIds[$index])->first();
                if ($warranty === null) {
                    return;
                }
                $claim = app(CreateWarrantyClaim::class)->handle($staff['cashier'], $warranty, $staff['branch'], [
                    'reported_problem' => 'Same problem again after the repair. Please check under warranty.',
                ]);
                app(ChangeRepairStatus::class)->handle($staff['cashier'], $claim, RepairStatus::ForDiagnosis, 'Warranty claim checked in', RepairStatus::Received);
            });
        }
    }

    /**
     * @param  list<string>  $flags
     * @return list<string>
     */
    private function path(string $target, array $flags): array
    {
        $work = ['assign', 'to_diagnosis', 'diagnose', 'to_approval', 'approve', 'charge'];
        if (in_array('additional', $flags, true)) {
            $work[] = 'additional';
        }
        if (in_array('reapproval', $flags, true)) {
            $work[] = 'estimate_change';
        }

        return match ($target) {
            'received' => [],
            'for_diagnosis' => ['assign', 'to_diagnosis'],
            'awaiting_approval' => ['assign', 'to_diagnosis', 'diagnose', 'to_approval'],
            'in_progress' => $work,
            'awaiting_parts' => [...$work, 'to_parts'],
            'for_quality_testing' => [...$work, 'to_testing'],
            'ready_for_pickup' => [...$work, 'to_testing', 'to_ready'],
            'released' => [...$work, 'to_testing', 'to_ready', 'pay', 'release'],
            'unrepairable' => ['assign', 'to_diagnosis', 'diagnose', 'unrepairable'],
            'cancelled' => match (true) {
                in_array('cancel_early', $flags, true) => ['cancel'],
                in_array('cancel_declined', $flags, true) => ['assign', 'to_diagnosis', 'diagnose', 'to_approval', 'cancel'],
                default => ['to_diagnosis', 'cancel'],
            },
            default => [],
        };
    }

    /**
     * @param  array{branch: Branch, cashier: User, manager: User, tech: User}  $staff
     * @param  array{0: string, 1: string, 2: list<string>, 3: string, 4: string}  $problem
     * @param  list<string>  $flags
     */
    private function perform(string $step, int $index, array $staff, array $problem, array $flags): void
    {
        // Act as the right person before touching any scoped model.
        $actorKey = $step === 'release' && in_array('short_warranty', $flags, true) ? 'manager' : self::ACTORS[$step];
        $this->actAs($staff[$actorKey]);

        $job = RepairJob::query()->findOrFail($this->jobIds[$index]);
        $status = RepairStatus::from($job->status_code);
        $move = fn (User $actor, RepairStatus $to, ?string $remarks = null, array $options = []) => app(ChangeRepairStatus::class)
            ->handle($actor, $job, $to, $remarks, $status, $options);

        switch ($step) {
            case 'assign':
                app(AssignRepairTechnician::class)->handle($staff['manager'], $job, $staff['tech']->id);
                break;
            case 'to_diagnosis':
                $move($staff['cashier'], RepairStatus::ForDiagnosis);
                break;
            case 'diagnose':
                app(AddRepairDiagnosis::class)->handle($staff['tech'], $job, [
                    'diagnosis' => $problem[3], 'procedure_notes' => 'Opened the device, tested the affected parts and checked the board.',
                    'recommended_action' => $problem[4], 'estimated_cost' => $this->quote($problem[2]),
                ]);
                break;
            case 'to_approval':
                $move($staff['tech'], RepairStatus::AwaitingApproval);
                break;
            case 'approve':
                $move($staff['tech'], RepairStatus::InProgress, 'Customer approved the estimate by phone');
                break;
            case 'charge':
                foreach ($problem[2] as $code) {
                    app(AddRepairCharge::class)->handle($staff['tech'], $job, ['kind' => 'labor', 'service_id' => Service::query()->where('code', $code)->firstOrFail()->id]);
                }
                break;
            case 'additional':
                app(AddRepairCharge::class)->handle($staff['manager'], $job, ['kind' => 'additional', 'description' => 'Rush service fee', 'amount' => '150.00']);
                break;
            case 'estimate_change':
                app(AddRepairDiagnosis::class)->handle($staff['tech'], $job, [
                    'diagnosis' => 'The main board is also affected. An extra repair is needed.',
                    'recommended_action' => 'Repair the power line on the board',
                    'estimated_cost' => bcadd($this->quote($problem[2]), '600', 2),
                ]);
                break;
            case 'to_parts':
                $move($staff['tech'], RepairStatus::AwaitingParts, 'Waiting for the part from the supplier');
                break;
            case 'to_testing':
                $move($staff['tech'], RepairStatus::ForQualityTesting);
                break;
            case 'to_ready':
                $move($staff['tech'], RepairStatus::ReadyForPickup);
                break;
            case 'pay':
                // The customer settles the bill before pickup, by e-wallet or bank transfer so no cash drawer is needed.
                $owing = (string) $job->fresh()->balance;
                if (bccomp($owing, '0', 2) > 0) {
                    $method = PaymentMethod::query()->where('code', $index % 2 === 0 ? 'gcash' : 'bank_transfer')->firstOrFail();
                    app(RepairBilling::class)->takePayment($staff['cashier'], $job, $method, $owing, null, 'DEMO-'.$job->tracking_number);
                }
                break;
            case 'release':
                $short = in_array('short_warranty', $flags, true);
                $actor = $short ? $staff['manager'] : $staff['cashier'];
                $move($actor, RepairStatus::Released, null, [
                    'confirm_name' => $job->customer->full_name,
                    'warranty_days' => $short ? 7 : null,
                ]);
                break;
            case 'unrepairable':
                $move($staff['tech'], RepairStatus::Unrepairable, 'Board damage is beyond economical repair');
                break;
            case 'cancel':
                $move($staff['cashier'], RepairStatus::Cancelled, in_array('cancel_declined', $flags, true)
                    ? 'Customer declined the estimate'
                    : 'Customer changed their mind');
                break;
        }
    }

    /**
     * @param  list<string>  $codes
     * @return numeric-string
     */
    private function quote(array $codes): string
    {
        /** @var numeric-string $total */
        $total = '0.00';
        foreach ($codes as $code) {
            /** @var numeric-string $price */
            $price = (string) Service::query()->where('code', $code)->firstOrFail()->standard_price;
            $total = bcadd($total, $price, 2);
        }

        return $total;
    }

    private function at(CarbonInterface $time, \Closure $run): void
    {
        $this->events[] = ['at' => $time->greaterThan($this->end) ? $this->end : $time, 'seq' => $this->seq++, 'run' => $run];
    }

    private function actAs(User $user): void
    {
        Auth::guard()->setUser($user);
    }
}
