<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\MovementType;
use App\Http\Controllers\Controller;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Services\BranchContext;
use App\Support\ReferenceLabel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The stock ledger, newest first. Route needs inventory.history. */
class MovementController extends Controller
{
    public function __construct(private readonly BranchContext $context) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'product' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::enum(MovementType::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $user = $request->user();
        $showCost = $user->can('products.view-cost');
        $branchId = $this->context->currentId($user);
        $timezone = $user->organization->timezone;

        // Branch and organization scopes already limit what this user may see.
        $movements = InventoryMovement::query()
            ->with(['product:id,sku,name', 'creator:id,name', 'branch:id,code', 'reference'])
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($filters['product'] ?? null, fn (Builder $q, $id) => $q->where('product_id', $id))
            ->when($filters['type'] ?? null, fn (Builder $q, $t) => $q->where('movement_type', $t))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->whereHas('product', fn (Builder $p) => $p
                ->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")->orWhere('barcode', 'like', "%{$s}%")))
            // The date range is in the business time zone, not the server's.
            ->when($filters['from'] ?? null, fn (Builder $q, string $d) => $q->where('created_at', '>=', now($timezone)->parse($d)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, string $d) => $q->where('created_at', '<=', now($timezone)->parse($d)->endOfDay()->utc()))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (InventoryMovement $m) => [
                'id' => $m->id,
                'at' => $m->created_at->toIso8601String(),
                'branch' => $m->branch->code,
                'product' => ['id' => $m->product->id, 'name' => $m->product->name, 'sku' => $m->product->sku],
                'type' => ['value' => $m->movement_type->value, 'label' => $m->movement_type->label()],
                'quantity' => $m->quantity,
                'balance_after' => $m->balance_after,
                'unit_cost' => $showCost ? $m->unit_cost : null,
                'total_cost' => $showCost ? $m->total_cost : null,
                'reference' => ReferenceLabel::for($m->reference, $m->reference_type, $m->reference_id),
                'by' => $m->creator->name,
                'notes' => $m->notes,
            ]);

        return Inertia::render('inventory/Movements', [
            'movements' => $movements,
            'filters' => $filters,
            'types' => collect(MovementType::cases())->map(fn (MovementType $t) => ['value' => $t->value, 'label' => $t->label()])->values(),
            'product' => ($filters['product'] ?? null) ? Product::query()->whereKey($filters['product'])->first(['id', 'name', 'sku']) : null,
            'can' => ['cost' => $showCost],
        ]);
    }
}
