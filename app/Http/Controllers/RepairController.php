<?php

namespace App\Http\Controllers;

use App\Actions\Repairs\ChangeRepairStatus;
use App\Enums\RepairStatus;
use App\Enums\RoleName;
use App\Http\Requests\Repairs\ChangeRepairStatusRequest;
use App\Http\Requests\Repairs\RepairIntakeRequest;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Device;
use App\Models\DeviceBrand;
use App\Models\RepairJob;
use App\Models\RepairPhoto;
use App\Models\RepairStatusHistory;
use App\Models\User;
use App\Services\BranchContext;
use App\Services\RepairIntakeService;
use App\Support\RepairWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RepairController extends Controller
{
    public function __construct(
        private readonly RepairIntakeService $intake,
        private readonly BranchContext $context,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', RepairJob::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:'.implode(',', array_column(RepairStatus::cases(), 'value'))],
        ]);
        $search = trim($filters['search'] ?? '');
        $digits = preg_replace('/^(63|0)/', '', preg_replace('/\D+/', '', $search) ?? '') ?? '';

        $jobs = RepairJob::query()
            ->visibleTo($request->user())
            ->with(['customer:id,full_name,phone', 'device:id,brand_text,model_text', 'technician:id,name', 'branch:id,code'])
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search, $digits) {
                $q->where('tracking_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('full_name', 'like', "%{$search}%")
                        ->when(strlen($digits) >= 3, fn ($c) => $c->orWhere('phone_normalized', 'like', "%{$digits}%")))
                    ->orWhereHas('device', fn ($d) => $d->where('imei', 'like', "%{$search}%")
                        ->orWhere('serial_number', 'like', "%{$search}%")
                        ->orWhere('model_text', 'like', "%{$search}%")
                        ->orWhere('brand_text', 'like', "%{$search}%"));
            }))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status_code', $s))
            ->latest('received_at')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (RepairJob $j) => [
                'id' => $j->id,
                'tracking_number' => $j->tracking_number,
                'customer' => $j->customer->full_name,
                'phone' => $j->customer->phone,
                'device' => trim("{$j->device->brand_text} {$j->device->model_text}"),
                'technician' => $j->technician?->name,
                'branch' => $j->branch->code,
                'status' => $this->statusPayload($j->status_code),
                'priority' => $j->priority,
                'received_at' => $j->received_at->toIso8601String(),
                'estimated_completion_at' => $j->estimated_completion_at?->toIso8601String(),
            ]);

        return Inertia::render('repairs/Index', [
            'jobs' => $jobs,
            'filters' => $filters,
            'statuses' => array_map(fn (RepairStatus $s) => ['value' => $s->value, 'label' => $s->label()], RepairStatus::cases()),
            'can' => ['create' => $request->user()->can('create', RepairJob::class)],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', RepairJob::class);

        $user = $request->user();
        $branches = $this->context->available($user);

        return Inertia::render('repairs/Create', [
            'branches' => $branches->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name])->values(),
            'currentBranchId' => $this->context->currentId($user) ?? ($branches->count() === 1 ? $branches->first()?->id : null),
            'technicians' => $user->can('repairs.assign')
                ? User::query()->where('is_active', true)->role(RoleName::Technician->value)->with('branches:id')->orderBy('name')->get()
                    ->map(fn (User $t) => ['value' => $t->id, 'label' => $t->name, 'branch_ids' => $t->branches->pluck('id')->values()])->values()
                : [],
            'brands' => DeviceBrand::query()->with('models:id,brand_id,name')->orderBy('name')->get()
                ->map(fn (DeviceBrand $b) => ['name' => $b->name, 'models' => $b->models->pluck('name')->sort()->values()])->values(),
            'canAssign' => $user->can('repairs.assign'),
            'maxPhotos' => RepairIntakeService::MAX_PHOTOS,
        ]);
    }

    public function store(RepairIntakeRequest $request): RedirectResponse
    {
        $branch = Branch::query()->findOrFail($request->integer('branch_id'));

        $job = $this->intake->receive(
            $request->user(),
            $branch,
            $request->intakeData(),
            $request->file('photos', []),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Repair :number received.', ['number' => $job->tracking_number])]);

        return to_route('repairs.show', $job);
    }

    public function show(Request $request, RepairJob $repair): Response
    {
        $this->authorize('view', $repair);

        $repair->load([
            'customer', 'device', 'technician:id,name', 'receiver:id,name', 'branch:id,code,name',
            'photos', 'statusHistories.changedBy:id,name',
        ]);
        $user = $request->user();

        return Inertia::render('repairs/Show', [
            'job' => [
                ...$repair->only(['id', 'tracking_number', 'priority', 'reported_problem', 'device_condition', 'physical_damage', 'accessories_received', 'initial_diagnosis', 'estimated_cost', 'down_payment', 'balance', 'warranty_days']),
                'status' => $this->statusPayload($repair->status_code),
                'received_at' => $repair->received_at->toIso8601String(),
                'estimated_completion_at' => $repair->estimated_completion_at?->toIso8601String(),
                'completed_at' => $repair->completed_at?->toIso8601String(),
                'released_at' => $repair->released_at?->toIso8601String(),
                // The passcode itself is never sent here. Revealing it is a separate audited action.
                'has_passcode' => $repair->device_passcode !== null,
                'branch' => $repair->branch->name,
                'technician' => $repair->technician?->name,
                'received_by' => $repair->receiver->name,
            ],
            'customer' => [
                ...$repair->customer->only(['id', 'customer_code', 'full_name', 'phone', 'email']),
                'can_open' => $user->can('customers.view'),
            ],
            'device' => $repair->device->only(['id', 'brand_text', 'model_text', 'imei', 'serial_number', 'color']),
            'transitions' => array_map(fn (RepairStatus $t) => [
                ...$this->statusPayload($t->value),
                'requires_remarks' => RepairStatus::from($repair->status_code)->requiresRemarks($t),
                'is_release' => $t === RepairStatus::Released,
            ], RepairWorkflow::allowedFor($user, $repair)),
            'can' => ['overrideBalance' => $user->can('repairs.override-balance')],
            'photos' => $repair->photos->map(fn (RepairPhoto $p) => [
                'id' => $p->id,
                'url' => route('repairs.photos.show', [$repair, $p]),
                'caption' => $p->caption,
                'stage' => $p->stage,
            ])->values(),
            'history' => $repair->statusHistories->sortByDesc('id')->map(fn (RepairStatusHistory $h) => [
                'id' => $h->id,
                'from' => $h->previous_status ? $this->statusPayload($h->previous_status) : null,
                'to' => $this->statusPayload($h->new_status),
                'by' => $h->changedBy->name,
                'remarks' => $h->remarks,
                'at' => $h->created_at->toIso8601String(),
            ])->values(),
        ]);
    }

    public function changeStatus(ChangeRepairStatusRequest $request, RepairJob $repair, ChangeRepairStatus $action): RedirectResponse
    {
        $action->handle(
            $request->user(),
            $repair,
            RepairStatus::from($request->input('status')),
            $request->input('remarks'),
            RepairStatus::from($request->input('from')),
            ['confirm_name' => $request->input('confirm_name'), 'override_balance' => $request->boolean('override_balance')],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Status updated.')]);

        return back();
    }

    public function photo(RepairJob $repair, int $photo): StreamedResponse
    {
        $this->authorize('view', $repair);

        $file = RepairPhoto::query()->where('repair_job_id', $repair->id)->findOrFail($photo);
        abort_unless(Storage::disk(RepairIntakeService::PHOTO_DISK)->exists($file->path), 404);

        return Storage::disk(RepairIntakeService::PHOTO_DISK)->response($file->path, null, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Customer picker for the intake form. */
    public function customers(Request $request): JsonResponse
    {
        $this->authorize('create', RepairJob::class);

        $term = trim($request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);
        $digits = preg_replace('/^(63|0)/', '', preg_replace('/\D+/', '', $term) ?? '') ?? '';

        $customers = Customer::query()
            ->where(fn ($q) => $q->where('full_name', 'like', "%{$term}%")->orWhere('customer_code', 'like', "%{$term}%")
                ->when(strlen($digits) >= 3, fn ($q) => $q->orWhere('phone_normalized', 'like', "%{$digits}%")))
            ->with('devices:id,customer_id,brand_text,model_text,imei')
            ->orderBy('full_name')->limit(8)->get();

        return response()->json(['customers' => $customers->map(fn (Customer $c) => [
            'id' => $c->id,
            'customer_code' => $c->customer_code,
            'full_name' => $c->full_name,
            'phone' => $c->phone,
            'devices' => $c->devices->map(fn (Device $d) => [
                'id' => $d->id,
                'name' => trim("{$d->brand_text} {$d->model_text}"),
                'imei' => $d->imei,
            ])->values(),
        ])->values()]);
    }

    /** @return array{code: string, label: string, color: string} */
    private function statusPayload(string $code): array
    {
        $status = RepairStatus::tryFrom($code);

        return ['code' => $code, 'label' => $status?->label() ?? $code, 'color' => $status?->color() ?? 'slate'];
    }
}
