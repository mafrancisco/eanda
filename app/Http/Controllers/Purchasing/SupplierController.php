<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SupplierProductRequest;
use App\Http\Requests\Purchasing\SupplierRequest;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Suppliers and what they sell. Viewing needs suppliers.view, changes need suppliers.manage. */
class SupplierController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
        ]);

        $rows = Supplier::query()
            ->withCount('catalog')
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")->orWhere('contact_person', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")))
            ->when(($filters['status'] ?? null) === 'active', fn (Builder $q) => $q->where('is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn (Builder $q) => $q->where('is_active', false))
            ->orderBy('name')->paginate(20)->withQueryString()
            ->through(fn (Supplier $s) => [
                'id' => $s->id,
                'code' => $s->code,
                'name' => $s->name,
                'contact_person' => $s->contact_person,
                'phone' => $s->phone,
                'payment_terms' => $s->payment_terms,
                'products' => $s->catalog_count,
                'is_active' => $s->is_active,
            ]);

        return Inertia::render('purchasing/suppliers/Index', [
            'suppliers' => $rows,
            'filters' => $filters,
            'can' => ['manage' => $request->user()->can('suppliers.manage')],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('purchasing/suppliers/Form', ['supplier' => null, 'suggestedCode' => $this->suggestCode()]);
    }

    public function store(SupplierRequest $request): RedirectResponse
    {
        $supplier = Supplier::query()->create($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier added.')]);

        return to_route('suppliers.show', $supplier);
    }

    public function show(Request $request, Supplier $supplier): Response
    {
        $user = $request->user();
        $cost = $user->can('products.view-cost');
        $supplier->load(['catalog.product:id,sku,name,unit']);

        $receipts = $user->can('inventory.history')
            ? PurchaseReceipt::query()->where('supplier_id', $supplier->id)->with('branch:id,code')
                ->withSum('items as units', 'quantity')->orderByDesc('id')->limit(10)->get()
                ->map(fn (PurchaseReceipt $r) => [
                    'id' => $r->id,
                    'receipt_number' => $r->receipt_number,
                    'received_at' => $r->received_at->toIso8601String(),
                    'branch' => $r->branch->code,
                    'units' => (int) $r->getAttribute('units'),
                    'supplier_invoice_no' => $r->supplier_invoice_no,
                ])->values()
            : [];

        return Inertia::render('purchasing/suppliers/Show', [
            'supplier' => [
                ...$supplier->only(['id', 'code', 'name', 'contact_person', 'phone', 'email', 'address', 'payment_terms', 'notes', 'is_active']),
                'catalog' => $supplier->catalog->sortBy(fn (SupplierProduct $c) => mb_strtolower($c->product->name))->map(fn (SupplierProduct $c) => [
                    'product_id' => $c->product_id,
                    'sku' => $c->product->sku,
                    'name' => $c->product->name,
                    'supplier_sku' => $c->supplier_sku,
                    'last_cost' => $cost ? $c->last_cost : null,
                    'lead_time_days' => $c->lead_time_days,
                ])->values(),
            ],
            'receipts' => $receipts,
            'can' => ['manage' => $user->can('suppliers.manage'), 'cost' => $cost, 'history' => $user->can('inventory.history')],
        ]);
    }

    public function edit(Supplier $supplier): Response
    {
        return Inertia::render('purchasing/suppliers/Form', [
            'supplier' => $supplier->only(['id', 'code', 'name', 'contact_person', 'phone', 'email', 'address', 'payment_terms', 'notes', 'is_active']),
            'suggestedCode' => null,
        ]);
    }

    public function update(SupplierRequest $request, Supplier $supplier): RedirectResponse
    {
        $supplier->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier updated.')]);

        return to_route('suppliers.show', $supplier);
    }

    public function status(Request $request, Supplier $supplier): RedirectResponse
    {
        $supplier->update(['is_active' => $request->boolean('is_active')]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $supplier->is_active ? __('Supplier activated.') : __('Supplier deactivated.')]);

        return back();
    }

    /** Adds a product to the supplier's catalog, or updates its line. */
    public function saveProduct(SupplierProductRequest $request, Supplier $supplier): RedirectResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($supplier, $data, $request): void {
            $line = SupplierProduct::query()->firstOrNew(['supplier_id' => $supplier->id, 'product_id' => $data['product_id']]);
            $before = $line->exists ? $line->only(['supplier_sku', 'last_cost', 'lead_time_days']) : [];
            $line->fill($data)->save();

            $this->audit->record('supplier.catalog_saved', $supplier, $before, $line->only(['product_id', 'supplier_sku', 'last_cost', 'lead_time_days']), actor: $request->user());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Catalog updated.')]);

        return back();
    }

    public function removeProduct(Request $request, Supplier $supplier, Product $product): RedirectResponse
    {
        $line = SupplierProduct::query()->where('supplier_id', $supplier->id)->where('product_id', $product->id)->firstOrFail();

        DB::transaction(function () use ($line, $supplier, $request): void {
            $this->audit->record('supplier.catalog_removed', $supplier, $line->only(['product_id', 'supplier_sku', 'last_cost']), [], actor: $request->user());
            $line->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Product removed from the catalog.')]);

        return back();
    }

    /** The next free SUP-### code. */
    private function suggestCode(): string
    {
        $last = Supplier::withTrashed()->where('code', 'regexp', '^SUP-[0-9]+$')
            ->selectRaw('MAX(CAST(SUBSTRING(code, 5) AS UNSIGNED)) as max_number')->value('max_number');

        return 'SUP-'.str_pad((string) ((int) $last + 1), 3, '0', STR_PAD_LEFT);
    }
}
