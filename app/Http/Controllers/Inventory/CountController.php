<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\InventoryStock;
use App\Models\ProductCategory;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Services\BranchContext;
use App\Services\StockCountService;
use App\Support\MovingAverage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Physical stock counts. Reading needs inventory.history. Each action has its own permission. */
class CountController extends Controller
{
    public function __construct(private readonly BranchContext $context, private readonly StockCountService $counts) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:draft,counting,review,posted,cancelled'],
        ]);
        $user = $request->user();
        $branchId = $this->context->currentId($user);

        $rows = StockCount::query()
            ->with(['branch:id,code', 'starter:id,name'])
            ->withCount(['items', 'items as counted_count' => fn (Builder $q) => $q->whereNotNull('counted_quantity')])
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where('count_number', 'like', "%{$s}%"))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->orderByRaw("status IN ('draft', 'counting', 'review') DESC")->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (StockCount $c) => [
                'id' => $c->id,
                'count_number' => $c->count_number,
                'status' => $c->status,
                'branch' => $c->branch->code,
                'products' => $c->items_count,
                'counted' => $c->getAttribute('counted_count'),
                'by' => $c->starter->name,
                'at' => $c->created_at->toIso8601String(),
            ]);

        return Inertia::render('inventory/counts/Index', [
            'counts' => $rows,
            'filters' => $filters,
            'can' => ['start' => $user->can('inventory.count')],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('inventory/counts/Create', [
            'branches' => $this->context->available($user)->map(fn ($b) => ['value' => $b->id, 'label' => "{$b->name} ({$b->code})"])->values(),
            'currentBranchId' => $this->context->currentId($user),
            'categories' => ProductCategory::query()->orderBy('name')->get(['id', 'name'])->map(fn (ProductCategory $c) => ['value' => $c->id, 'label' => $c->name])->values(),
            'maxProducts' => StockCountService::MAX_PRODUCTS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('inventory.count'), 403);

        $org = $request->user()->organization_id;
        $data = $request->validate([
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $org)->where('is_active', true)],
            'category_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')->where('organization_id', $org)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        abort_unless($request->user()->canAccessBranch($data['branch_id']), 403);

        $count = $this->counts->create($request->user(), Branch::query()->findOrFail((int) $data['branch_id']), $data['category_id'] ?? null, $data['notes'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Count created. Start counting when you are ready.')]);

        return to_route('inventory.counts.show', $count);
    }

    public function show(Request $request, StockCount $count): Response
    {
        $count->load(['branch:id,code,name', 'starter:id,name', 'submitter:id,name', 'poster:id,name', 'items.product:id,sku,name,unit']);
        $user = $request->user();
        $cost = $user->can('products.view-cost');
        $isPoster = $user->can('inventory.count-post');
        // Counters do not see what the system expects, so they count what is really on the shelf.
        $sees = $isPoster || $count->status === StockCount::POSTED;
        $current = $sees
            ? InventoryStock::query()->withoutGlobalScopes()->where('branch_id', $count->branch_id)->pluck('quantity_on_hand', 'product_id')
            : collect();

        $items = $count->items->sortBy(fn (StockCountItem $i) => mb_strtolower($i->product->name))->map(function (StockCountItem $i) use ($count, $sees, $cost, $current) {
            $now = (int) ($current[$i->product_id] ?? 0);
            $counted = $i->counted_quantity;
            $reviewing = in_array($count->status, [StockCount::REVIEW, StockCount::COUNTING], true);

            return [
                'id' => $i->id,
                'sku' => $i->product->sku,
                'name' => $i->product->name,
                'unit' => $i->product->unit,
                'counted' => $counted,
                'system' => $sees && $count->status !== StockCount::DRAFT ? $i->system_quantity : null,
                // What posting would change right now, and whether stock moved since counting began.
                'now' => $sees && $count->status === StockCount::REVIEW ? $now : null,
                'moved' => $sees && $reviewing && $now !== $i->system_quantity,
                'difference' => $counted === null ? null : ($count->status === StockCount::POSTED ? $i->variance : ($sees && $count->status === StockCount::REVIEW ? $counted - $now : null)),
                'unit_cost' => $cost ? $i->unit_cost : null,
            ];
        })->values();

        $pending = $items->filter(fn ($i) => $i['counted'] !== null && is_int($i['difference']) && $i['difference'] !== 0);
        $gain = $pending->where('difference', '>', 0)->sum('difference');
        $loss = -$pending->where('difference', '<', 0)->sum('difference');

        return Inertia::render('inventory/counts/Show', [
            'count' => [
                'id' => $count->id,
                'count_number' => $count->count_number,
                'status' => $count->status,
                'branch' => $count->branch->name,
                'notes' => $count->notes,
                'review_note' => $count->review_note,
                'started_by' => $count->starter->name,
                'submitted_by' => $count->submitter?->name,
                'submitted_at' => $count->submitted_at?->toIso8601String(),
                'posted_by' => $count->poster?->name,
                'posted_at' => $count->posted_at?->toIso8601String(),
                'created_at' => $count->created_at->toIso8601String(),
                'items' => $items,
                'summary' => [
                    'lines' => $items->count(),
                    'counted' => $items->whereNotNull('counted')->count(),
                    'gain' => $gain,
                    'loss' => $loss,
                    'value' => $cost && $sees ? MovingAverage::round($pending->reduce(fn (string $carry, array $i) => bcadd(MovingAverage::num($carry), bcmul(MovingAverage::num($i['difference']), MovingAverage::num((string) $i['unit_cost']), 6), 6), '0'), 2) : null,
                ],
            ],
            'can' => [
                'start' => $count->status === StockCount::DRAFT && $user->can('inventory.count'),
                'count' => $count->status === StockCount::COUNTING && $user->can('inventory.count'),
                'review' => $count->status === StockCount::REVIEW && $isPoster,
                'cancel' => in_array($count->status, StockCount::OPEN, true) && $user->can('inventory.count'),
                'own' => ! $user->can('branches.access-all') && in_array($user->id, [$count->started_by, $count->submitted_by], true),
                'blind' => ! $sees,
                'cost' => $cost,
            ],
        ]);
    }

    public function start(Request $request, StockCount $count): RedirectResponse
    {
        $this->counts->start($request->user(), $count);

        return $this->done(__('Counting started. Expected quantities are now fixed.'));
    }

    public function save(Request $request, StockCount $count): RedirectResponse
    {
        $this->counts->saveCounts($request->user(), $count, $this->counted($request));

        return $this->done(__('Counts saved.'));
    }

    public function submit(Request $request, StockCount $count): RedirectResponse
    {
        $this->counts->submit($request->user(), $count, $this->counted($request));

        return $this->done(__('Count sent for review.'));
    }

    public function recount(Request $request, StockCount $count): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $this->counts->recount($request->user(), $count, $data['note']);

        return $this->done(__('Sent back for a recount.'));
    }

    public function post(Request $request, StockCount $count): RedirectResponse
    {
        $this->counts->post($request->user(), $count);

        return $this->done(__('Count posted. Stock now matches what was counted.'));
    }

    public function cancel(Request $request, StockCount $count): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->counts->cancel($request->user(), $count, $data['note'] ?? null);

        return $this->done(__('Count cancelled.'));
    }

    /** @return array<int|string, int|string|null> */
    private function counted(Request $request): array
    {
        return $request->validate([
            'counts' => ['nullable', 'array', 'max:'.StockCountService::MAX_PRODUCTS],
            'counts.*' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ])['counts'] ?? [];
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
