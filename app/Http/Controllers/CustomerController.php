<?php

namespace App\Http\Controllers;

use App\Enums\RepairStatus;
use App\Http\Requests\Customers\CustomerRequest;
use App\Models\Customer;
use App\Models\Device;
use App\Models\RepairJob;
use App\Services\CustomerService;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function __construct(private readonly CustomerService $customers) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Customer::class);

        $filters = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = trim($filters['search'] ?? '');
        // Partial numbers match without a leading 0 or country code 63.
        $digits = preg_replace('/^(63|0)/', '', preg_replace('/\D+/', '', $search) ?? '') ?? '';

        $rows = Customer::query()
            ->withCount('repairJobs')
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search, $digits) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('customer_code', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
                if (strlen($digits) >= 3) {
                    $q->orWhere('phone_normalized', 'like', "%{$digits}%");
                }
            }))
            ->orderBy('full_name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Customer $c) => [
                'id' => $c->id,
                'customer_code' => $c->customer_code,
                'full_name' => $c->full_name,
                'phone' => $c->phone,
                'email' => $c->email,
                'repairs_count' => $c->repair_jobs_count,
                'is_repeat' => $c->repair_jobs_count >= 2,
                'can' => [
                    'update' => $request->user()->can('update', $c),
                ],
            ]);

        return Inertia::render('customers/Index', [
            'customers' => $rows,
            'filters' => ['search' => $filters['search'] ?? null],
            'can' => ['create' => $request->user()->can('create', Customer::class)],
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Customer::class);

        return Inertia::render('customers/Form', ['customer' => null]);
    }

    public function store(CustomerRequest $request): RedirectResponse
    {
        $data = $request->validated();

        if ($blocked = $this->unconfirmedDuplicate($request, null)) {
            return $blocked;
        }

        $customer = $this->customers->create($data, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Customer :code registered.', ['code' => $customer->customer_code])]);

        return to_route('customers.show', $customer);
    }

    public function show(Request $request, Customer $customer): Response
    {
        $this->authorize('view', $customer);

        $repairs = RepairJob::query()
            ->where('customer_id', $customer->id)
            ->with('device:id,brand_text,model_text')
            ->latest('received_at')
            ->limit(50)
            ->get();

        return Inertia::render('customers/Show', [
            'customer' => [
                ...$customer->only(['id', 'customer_code', 'full_name', 'phone', 'email', 'address', 'notes']),
                'registered_at' => $customer->created_at?->toIso8601String(),
                'is_repeat' => $repairs->count() >= 2,
            ],
            'devices' => Device::query()->where('customer_id', $customer->id)->orderBy('brand_text')->get()
                ->map(fn (Device $d) => [
                    'id' => $d->id,
                    'name' => trim("{$d->brand_text} {$d->model_text}"),
                    'imei' => $d->imei,
                    'serial_number' => $d->serial_number,
                    'color' => $d->color,
                ]),
            'repairs' => $repairs->map(fn (RepairJob $r) => [
                'id' => $r->id,
                'tracking_number' => $r->tracking_number,
                'device' => $r->device ? trim("{$r->device->brand_text} {$r->device->model_text}") : null,
                'status' => RepairStatus::tryFrom($r->status_code)?->label() ?? $r->status_code,
                'received_at' => $r->received_at->toIso8601String(),
                'estimated_cost' => $r->estimated_cost,
            ]),
            'can' => [
                'update' => $request->user()->can('update', $customer),
                'delete' => $request->user()->can('delete', $customer),
            ],
        ]);
    }

    public function edit(Customer $customer): Response
    {
        $this->authorize('update', $customer);

        return Inertia::render('customers/Form', [
            'customer' => $customer->only(['id', 'customer_code', 'full_name', 'phone', 'email', 'address', 'notes']),
        ]);
    }

    public function update(CustomerRequest $request, Customer $customer): RedirectResponse
    {
        $data = $request->validated();

        if (PhoneNumber::normalize($data['phone']) !== $customer->phone_normalized
            && ($blocked = $this->unconfirmedDuplicate($request, $customer->id))) {
            return $blocked;
        }

        $this->customers->update($customer, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Customer saved.')]);

        return to_route('customers.show', $customer);
    }

    public function destroy(Customer $customer): RedirectResponse
    {
        $this->authorize('delete', $customer);

        if (RepairJob::withoutGlobalScope('branch')->where('customer_id', $customer->id)->exists()) {
            return back()->withErrors(['delete' => __('This customer has repair history and cannot be deleted.')]);
        }

        $customer->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Customer deleted.')]);

        return to_route('customers.index');
    }

    /** Used by the forms to warn about an existing customer while typing. */
    public function duplicates(Request $request): JsonResponse
    {
        $this->authorize('create', Customer::class);

        $data = $request->validate([
            'phone' => ['required', 'string', 'max:50'],
            'ignore' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'duplicates' => $this->customers->duplicatesOf($data['phone'], $data['ignore'] ?? null)
                ->map(fn (Customer $c) => $c->only(['id', 'customer_code', 'full_name', 'phone']))->values(),
        ]);
    }

    private function unconfirmedDuplicate(CustomerRequest $request, ?int $ignoreId): ?RedirectResponse
    {
        if ($request->boolean('confirm_duplicate')) {
            return null;
        }

        $matches = $this->customers->duplicatesOf($request->input('phone'), $ignoreId);

        if ($matches->isEmpty()) {
            return null;
        }

        return back()->withInput()->withErrors([
            'confirm_duplicate' => __('A customer with this phone number already exists: :names. Confirm to save anyway.', [
                'names' => $matches->map(fn (Customer $c) => "{$c->full_name} ({$c->customer_code})")->implode(', '),
            ]),
        ]);
    }
}
