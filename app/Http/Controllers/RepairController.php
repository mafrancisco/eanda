<?php

namespace App\Http\Controllers;

use App\Actions\Repairs\AssignRepairTechnician;
use App\Actions\Repairs\ChangeRepairStatus;
use App\Actions\Repairs\UpdateRepairDetails;
use App\Enums\RepairStatus;
use App\Enums\RoleName;
use App\Http\Requests\Repairs\AssignTechnicianRequest;
use App\Http\Requests\Repairs\ChangeRepairStatusRequest;
use App\Http\Requests\Repairs\RepairIntakeRequest;
use App\Http\Requests\Repairs\UpdateRepairDetailsRequest;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Device;
use App\Models\DeviceBrand;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\RepairDiagnosis;
use App\Models\RepairJob;
use App\Models\RepairLabor;
use App\Models\RepairPart;
use App\Models\RepairPhoto;
use App\Models\RepairStatusHistory;
use App\Models\Service;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BranchContext;
use App\Services\CashDrawerService;
use App\Services\RepairIntakeService;
use App\Services\RepairTotals;
use App\Services\SettingsService;
use App\Services\WarrantyService;
use App\Support\RepairRow;
use App\Support\RepairWorkflow;
use App\Support\Technicians;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RepairController extends Controller
{
    public function __construct(
        private readonly RepairIntakeService $intake,
        private readonly BranchContext $context,
        private readonly RepairTotals $totals,
        private readonly WarrantyService $warranties,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', RepairJob::class);

        $user = $request->user();
        $branchIds = $user->accessibleBranchIds();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:'.implode(',', array_column(RepairStatus::cases(), 'value'))],
            'technician' => ['nullable', 'regex:/^(unassigned|[0-9]+)$/'],
            'branch' => ['nullable', 'integer', Rule::in($branchIds)],
            'priority' => ['nullable', 'in:normal,urgent'],
            'overdue' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $search = trim($filters['search'] ?? '');
        $digits = preg_replace('/^(63|0)/', '', preg_replace('/\D+/', '', $search) ?? '') ?? '';
        $today = RepairRow::today($user->organization->timezone);
        $terminal = array_map(fn (RepairStatus $s) => $s->value, array_filter(RepairStatus::cases(), fn (RepairStatus $s) => $s->isTerminal()));

        $jobs = RepairJob::query()
            ->visibleTo($user)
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
            ->when($filters['technician'] ?? null, fn ($q, $t) => $t === 'unassigned' ? $q->whereNull('technician_id') : $q->where('technician_id', (int) $t))
            ->when($filters['branch'] ?? null, fn ($q, $b) => $q->where('branch_id', $b))
            ->when($filters['priority'] ?? null, fn ($q, $p) => $q->where('priority', $p))
            ->when($request->boolean('overdue'), fn ($q) => $q->whereNotIn('status_code', $terminal)->whereDate('estimated_completion_at', '<', $today))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('received_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('received_at', '<=', $d))
            ->latest('received_at')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (RepairJob $j) => RepairRow::make($j, $today));

        return Inertia::render('repairs/Index', [
            'jobs' => $jobs,
            'filters' => $filters,
            'statuses' => array_map(fn (RepairStatus $s) => ['value' => $s->value, 'label' => $s->label()], RepairStatus::cases()),
            'technicians' => User::query()->where('is_active', true)->role(RoleName::Technician->value)->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $t) => ['value' => (string) $t->id, 'label' => $t->name])->prepend(['value' => 'unassigned', 'label' => 'Unassigned'])->values(),
            'branches' => $this->context->available($user)->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name])->values(),
            'can' => ['create' => $user->can('create', RepairJob::class)],
        ]);
    }

    /** Open jobs assigned to the current user, grouped by status. */
    public function mine(Request $request): Response
    {
        $this->authorize('viewAny', RepairJob::class);

        $user = $request->user();
        $today = RepairRow::today($user->organization->timezone);
        $jobs = RepairJob::query()
            ->where('technician_id', $user->id)
            ->whereNotIn('status_code', array_map(fn (RepairStatus $s) => $s->value, array_filter(RepairStatus::cases(), fn (RepairStatus $s) => $s->isTerminal())))
            ->with(['customer:id,full_name,phone', 'device:id,brand_text,model_text', 'technician:id,name', 'branch:id,code'])
            ->orderByRaw("priority = 'urgent' desc")
            ->orderBy('estimated_completion_at')
            ->orderBy('received_at')
            ->get()
            ->map(fn (RepairJob $j) => RepairRow::make($j, $today));

        $columns = collect(RepairStatus::cases())->reject(fn (RepairStatus $s) => $s->isTerminal())
            ->map(fn (RepairStatus $s) => [
                'status' => RepairRow::status($s->value),
                'jobs' => $jobs->where('status.code', $s->value)->values(),
            ])->values();

        return Inertia::render('repairs/Mine', [
            'columns' => $columns,
            'total' => $jobs->count(),
            'overdue' => $jobs->where('is_overdue', true)->count(),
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
            'canTakePayment' => $user->can('payments.accept'),
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort_order')->get()
                ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name, 'is_cash' => $m->isCash(), 'requires_reference' => $m->requires_reference])->values(),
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

    public function update(UpdateRepairDetailsRequest $request, RepairJob $repair, UpdateRepairDetails $action): RedirectResponse
    {
        $changed = $action->handle($request->user(), $repair, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => $changed ? __('Job details updated.') : __('No changes to save.')]);

        return back();
    }

    public function show(Request $request, RepairJob $repair): Response
    {
        $this->authorize('view', $repair);

        $repair->load([
            'customer', 'device', 'technician:id,name', 'receiver:id,name', 'branch:id,code,name',
            'photos', 'statusHistories.changedBy:id,name', 'diagnoses', 'labor', 'parts.product:id,sku,name', 'parts.recorder:id,name', 'warranties', 'transaction.payments.method', 'transaction.payments.receiver:id,name', 'originalJob:id,tracking_number',
        ]);
        $user = $request->user();

        return Inertia::render('repairs/Show', [
            'job' => [
                ...$repair->only(['id', 'branch_id', 'tracking_number', 'priority', 'reported_problem', 'device_condition', 'physical_damage', 'accessories_received', 'initial_diagnosis', 'estimated_cost', 'down_payment', 'balance', 'warranty_days']),
                'status' => RepairRow::status($repair->status_code),
                'received_at' => $repair->received_at->toIso8601String(),
                'estimated_completion_at' => $repair->estimated_completion_at?->toIso8601String(),
                'completed_at' => $repair->completed_at?->toIso8601String(),
                'released_at' => $repair->released_at?->toIso8601String(),
                // The passcode itself is never sent here. Revealing it is a separate audited action.
                'has_passcode' => $repair->device_passcode !== null,
                'branch' => $repair->branch->name,
                'technician' => $repair->technician?->name,
                'technician_id' => $repair->technician_id,
                'received_by' => $repair->receiver->name,
            ],
            'customer' => [
                ...$repair->customer->only(['id', 'customer_code', 'full_name', 'phone', 'email']),
                'can_open' => $user->can('customers.view'),
            ],
            'device' => $repair->device->only(['id', 'brand_text', 'model_text', 'imei', 'serial_number', 'color']),
            'transitions' => array_map(fn (RepairStatus $t) => [
                ...RepairRow::status($t->value),
                'requires_remarks' => RepairStatus::from($repair->status_code)->requiresRemarks($t),
                'is_release' => $t === RepairStatus::Released,
            ], RepairWorkflow::allowedFor($user, $repair)),
            'diagnoses' => $repair->diagnoses->sortByDesc('id')->map(fn (RepairDiagnosis $d) => [
                'id' => $d->id,
                'diagnosis' => $d->diagnosis,
                'procedure_notes' => $d->procedure_notes,
                'recommended_action' => $d->recommended_action,
                'estimated_cost' => $d->estimated_cost,
                'approved_at' => $d->customer_approved_at?->toIso8601String(),
                'approval_note' => $d->approval_note,
                'at' => $d->created_at->toIso8601String(),
                'by' => User::withoutGlobalScopes()->whereKey($d->technician_id)->value('name'),
            ])->values(),
            'charges' => $repair->labor->sortBy('id')->map(fn (RepairLabor $c) => [
                'id' => $c->id,
                'kind' => $c->kind,
                'description' => $c->description,
                'amount' => $c->amount,
                'at' => $c->created_at->toIso8601String(),
            ])->values(),
            'parts' => $repair->parts->sortBy('id')->map(fn (RepairPart $p) => [
                'id' => $p->id,
                'sku' => $p->product->sku,
                'name' => $p->product->name,
                'quantity' => $p->quantity,
                'unit_price' => $p->unit_price,
                'status' => $p->status,
                'reversal_reason' => $p->reversal_reason,
                'by' => $p->recorder->name,
                'at' => $p->created_at->toIso8601String(),
            ])->values(),
            'payments' => $repair->transaction ? $repair->transaction->payments->sortBy('id')->map(fn (Payment $p) => [
                'id' => $p->id,
                'payment_number' => $p->payment_number,
                'method' => $p->method->name,
                'amount' => $p->amount,
                'change_given' => $p->change_given,
                'reference_no' => $p->reference_no,
                'kind' => $p->kind,
                'status' => $p->status,
                'by' => $p->receiver->name,
                'at' => $p->paid_at->toIso8601String(),
            ])->values() : [],
            'transaction' => $repair->transaction ? [
                'id' => $repair->transaction->id,
                'number' => $repair->transaction->transaction_number,
                'status' => $repair->transaction->status,
                'can_open' => $user->can('transactions.view') && ($user->can('transactions.void') || $repair->transaction->cashier_id === $user->id),
            ] : null,
            'paymentMethods' => $user->can('payments.accept')
                ? PaymentMethod::query()->where('is_active', true)->orderBy('sort_order')->get()
                    ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name, 'is_cash' => $m->isCash(), 'requires_reference' => $m->requires_reference])->values()
                : [],
            'drawerOpen' => app(CashDrawerService::class)->openFor($user, $repair->branch_id) !== null,
            'totals' => [
                'estimate' => $repair->estimated_cost,
                'approved_estimate' => $repair->approved_estimate,
                'charges' => $this->totals->charges($repair),
                'parts' => $this->totals->parts($repair),
                'down_payment' => $repair->down_payment,
                'balance' => $repair->balance,
            ],
            'needs_reapproval' => $repair->needsReapproval(),
            'claim_of' => $repair->originalJob ? ['id' => $repair->originalJob->id, 'tracking_number' => $repair->originalJob->tracking_number] : null,
            'warranty' => ($w = $repair->warranties->sortByDesc('id')->first()) ? [
                ...$this->warranties->state($w, now($user->organization->timezone)->toDateString()),
                'start_date' => $w->start_date->toDateString(),
                'end_date' => $w->end_date->toDateString(),
                'coverage' => $w->coverage,
                'conditions' => $w->conditions,
                'voided_reason' => $w->voided_reason,
            ] : null,
            'paperSize' => (string) app(SettingsService::class)->get($user->organization, 'receipt.paper_size', '80mm'),
            'release' => [
                'warranty_days' => $this->warranties->daysFor($repair),
                'can_set_warranty' => $user->can('warranties.manage'),
            ],
            'services' => $user->can('recordCharges', $repair)
                ? Service::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'standard_price'])
                    ->map(fn (Service $svc) => ['id' => $svc->id, 'label' => "{$svc->code} · {$svc->name}", 'price' => $svc->standard_price])->values()
                : [],
            'can' => [
                'print' => $user->can('print', $repair),
                'viewPasscode' => $repair->device_passcode !== null && $user->can('viewPasscode', $repair),
                'diagnose' => $user->can('diagnose', $repair),
                'recordCharges' => $user->can('recordCharges', $repair),
                'customCharges' => $user->can('repairs.custom-charges'),
                'allowNegative' => $user->can('inventory.allow-negative'),
                'takePayment' => $user->can('payments.accept') && RepairStatus::from($repair->status_code) !== RepairStatus::Cancelled,
                'overridePrice' => $user->can('prices.override'),
                'approveEstimate' => $user->can('approveEstimate', $repair),
                'overrideBalance' => $user->can('repairs.override-balance'),
                'update' => $user->can('update', $repair),
                'assign' => $user->can('repairs.assign') && ! RepairStatus::from($repair->status_code)->isTerminal(),
            ],
            'technicians' => $user->can('repairs.assign') && ! RepairStatus::from($repair->status_code)->isTerminal()
                ? Technicians::forBranch($repair->branch_id, $repair->organization_id)->orderBy('name')->get(['users.id', 'users.name'])
                    ->map(fn (User $t) => ['value' => $t->id, 'label' => $t->name])->values()
                : [],
            'photos' => $repair->photos->map(fn (RepairPhoto $p) => [
                'id' => $p->id,
                'url' => route('repairs.photos.show', [$repair, $p]),
                'caption' => $p->caption,
                'stage' => $p->stage,
            ])->values(),
            'history' => $repair->statusHistories->sortByDesc('id')->map(fn (RepairStatusHistory $h) => [
                'id' => $h->id,
                'from' => $h->previous_status ? RepairRow::status($h->previous_status) : null,
                'to' => RepairRow::status($h->new_status),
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
            [
                'confirm_name' => $request->input('confirm_name'),
                'override_balance' => $request->boolean('override_balance'),
                'warranty_days' => $request->filled('warranty_days') ? $request->integer('warranty_days') : null,
            ],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Status updated.')]);

        return back();
    }

    public function assign(AssignTechnicianRequest $request, RepairJob $repair, AssignRepairTechnician $action): RedirectResponse
    {
        $technicianId = $request->filled('technician_id') ? $request->integer('technician_id') : null;
        $action->handle($request->user(), $repair, $technicianId);

        Inertia::flash('toast', ['type' => 'success', 'message' => $technicianId ? __('Technician assigned.') : __('Technician removed.')]);

        return back();
    }

    /**
     * Reveals the stored passcode to one authorized user. POST so browsers and
     * proxies never cache or prefetch it. Each reveal is written to the audit
     * trail without the value.
     */
    public function revealPasscode(Request $request, RepairJob $repair, AuditLogger $audit): JsonResponse
    {
        $this->authorize('viewPasscode', $repair);

        $audit->record('repair_job.passcode_revealed', $repair, actor: $request->user());

        return response()->json(['passcode' => $repair->device_passcode])
            ->header('Cache-Control', 'no-store, private');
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
}
