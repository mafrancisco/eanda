<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\User;
use App\Support\MovingAverage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A physical count: draft, counting, review, posted. Counting only records numbers. Posting sets
 * each counted product to exactly the counted quantity, and writes the difference as ledger lines
 * that name the count. Products nobody counted are left alone.
 */
class StockCountService
{
    /** A count this big is better split by category. */
    public const MAX_PRODUCTS = 1000;

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly DocumentNumberService $numbers,
        private readonly AuditLogger $audit,
        private readonly StockNotifier $notifier,
    ) {}

    public function create(User $actor, Branch $branch, ?int $categoryId, ?string $notes): StockCount
    {
        abort_unless($actor->can('inventory.count') && $actor->canAccessBranch($branch), 403);

        return DB::transaction(function () use ($actor, $branch, $categoryId, $notes): StockCount {
            // One count at a time per branch. Locking the branch row keeps two requests from both passing the check.
            Branch::query()->withoutGlobalScopes()->whereKey($branch->id)->lockForUpdate()->firstOrFail();

            if (StockCount::query()->withoutGlobalScopes()->where('branch_id', $branch->id)->whereIn('status', StockCount::OPEN)->exists()) {
                throw ValidationException::withMessages(['branch_id' => __('This branch already has a count in progress. Finish or cancel it first.')]);
            }

            $products = $this->productsToCount($branch, $categoryId);
            if ($products->isEmpty()) {
                throw ValidationException::withMessages(['category_id' => __('There are no products to count here.')]);
            }
            if ($products->count() > self::MAX_PRODUCTS) {
                throw ValidationException::withMessages(['category_id' => __('That is :n products. Count one category at a time (up to :max).', ['n' => $products->count(), 'max' => self::MAX_PRODUCTS])]);
            }

            $count = new StockCount;
            $count->forceFill([
                'organization_id' => $branch->organization_id,
                'branch_id' => $branch->id,
                'count_number' => $this->numbers->next(DocumentType::StockCount, $branch),
                'status' => StockCount::DRAFT,
                'started_by' => $actor->id,
                'notes' => $notes,
            ])->save();

            $this->snapshot($count, $branch, $products);

            $this->audit->record('inventory.count_created', $count, [], ['count_number' => $count->count_number, 'products' => $products->count()], branchId: $branch->id, actor: $actor);

            return $count;
        });
    }

    /** Freezes the "expected" quantities at the moment counting begins. */
    public function start(User $actor, StockCount $count): StockCount
    {
        return DB::transaction(function () use ($actor, $count): StockCount {
            $locked = $this->lock($count, [StockCount::DRAFT]);
            $this->authorizeCounter($actor, $locked);

            $branch = Branch::query()->withoutGlobalScopes()->findOrFail($locked->branch_id);
            $this->refreshSnapshot($locked, $branch);

            $locked->forceFill(['status' => StockCount::COUNTING])->save();
            $this->audit->record('inventory.count_started', $locked, ['status' => StockCount::DRAFT], ['status' => StockCount::COUNTING], branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    /**
     * Saves what was counted so far. An empty value means "not counted yet".
     *
     * @param  array<int|string, int|string|null>  $counts  count item id => counted quantity
     */
    public function saveCounts(User $actor, StockCount $count, array $counts): StockCount
    {
        return DB::transaction(function () use ($actor, $count, $counts): StockCount {
            $locked = $this->lock($count, [StockCount::COUNTING]);
            $this->authorizeCounter($actor, $locked);

            $items = $locked->items()->get()->keyBy('id');
            foreach ($counts as $itemId => $value) {
                $item = $items->get((int) $itemId) ?? throw ValidationException::withMessages(['counts' => __('A line does not belong to this count.')]);
                $item->forceFill(['counted_quantity' => $value === null || $value === '' ? null : (int) $value])->save();
            }

            return $locked;
        });
    }

    /** @param  array<int|string, int|string|null>  $counts  optional last numbers to save first */
    public function submit(User $actor, StockCount $count, array $counts = []): StockCount
    {
        $submitted = DB::transaction(function () use ($actor, $count, $counts): StockCount {
            if ($counts !== []) {
                $this->saveCounts($actor, $count, $counts);
            }

            $locked = $this->lock($count, [StockCount::COUNTING]);
            $this->authorizeCounter($actor, $locked);

            if (! $locked->items()->whereNotNull('counted_quantity')->exists()) {
                throw ValidationException::withMessages(['counts' => __('Count at least one product first.')]);
            }

            $locked->forceFill(['status' => StockCount::REVIEW, 'submitted_by' => $actor->id, 'submitted_at' => now(), 'review_note' => null])->save();
            $this->audit->record('inventory.count_submitted', $locked, ['status' => StockCount::COUNTING], ['status' => StockCount::REVIEW], branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });

        $this->notifier->countSubmitted($submitted, $actor);

        return $submitted;
    }

    /** A reviewer sends the count back, usually because stock moved or a number looks wrong. */
    public function recount(User $actor, StockCount $count, string $note): StockCount
    {
        return DB::transaction(function () use ($actor, $count, $note): StockCount {
            $locked = $this->lock($count, [StockCount::REVIEW]);
            abort_unless($actor->can('inventory.count-post') && $actor->canAccessBranch($locked->branch_id), 403);

            $locked->forceFill(['status' => StockCount::COUNTING, 'review_note' => $note])->save();
            $this->audit->record('inventory.count_recount', $locked, ['status' => StockCount::REVIEW], ['status' => StockCount::COUNTING], $note, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    public function cancel(User $actor, StockCount $count, ?string $note): StockCount
    {
        return DB::transaction(function () use ($actor, $count, $note): StockCount {
            $locked = $this->lock($count, StockCount::OPEN);
            abort_unless($actor->can('inventory.count') && $actor->canAccessBranch($locked->branch_id), 403);

            $before = $locked->status;
            $locked->forceFill(['status' => StockCount::CANCELLED, 'review_note' => $note])->save();
            $this->audit->record('inventory.count_cancelled', $locked, ['status' => $before], ['status' => StockCount::CANCELLED], $note, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    /** Sets every counted product to its counted quantity. Nobody signs off a count they ran themselves, except an all-branch owner. */
    public function post(User $actor, StockCount $count): StockCount
    {
        return DB::transaction(function () use ($actor, $count): StockCount {
            $locked = $this->lock($count, [StockCount::REVIEW]);
            abort_unless($actor->can('inventory.count-post') && $actor->canAccessBranch($locked->branch_id), 403);

            if (! $actor->can('branches.access-all') && in_array($actor->id, [$locked->started_by, $locked->submitted_by], true)) {
                throw ValidationException::withMessages(['count' => __('Another manager must post a count you ran.')]);
            }

            $branch = Branch::query()->withoutGlobalScopes()->findOrFail($locked->branch_id);
            $items = $locked->items()->whereNotNull('counted_quantity')->orderBy('product_id')->get();
            $products = Product::query()->withTrashed()->whereIn('id', $items->pluck('product_id'))->get()->keyBy('id');

            $gain = 0;
            $loss = 0;
            $value = '0';
            foreach ($items as $item) {
                ['movement' => $movement, 'change' => $change] = $this->inventory->setOnHand(
                    $actor, $branch, $products->get($item->product_id) ?? abort(422), (int) $item->counted_quantity, $locked, "Stock count {$locked->count_number}",
                );

                $item->forceFill(['variance' => $change, 'unit_cost' => $movement->unit_cost ?? $item->unit_cost])->save();

                if ($movement !== null) {
                    $change > 0 ? $gain += $change : $loss += -$change;
                    $value = bcadd($value, MovingAverage::num((string) $movement->total_cost), 2);
                }
            }

            $locked->forceFill(['status' => StockCount::POSTED, 'posted_by' => $actor->id, 'posted_at' => now()])->save();
            $this->audit->record('inventory.count_posted', $locked, ['status' => StockCount::REVIEW], [
                'status' => StockCount::POSTED, 'counted' => $items->count(), 'units_gained' => $gain, 'units_lost' => $loss, 'value_change' => $value,
            ], branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    /** @return Collection<int, Product> Active products, plus anything that still holds stock. */
    private function productsToCount(Branch $branch, ?int $categoryId): Collection
    {
        $withStock = InventoryStock::query()->withoutGlobalScopes()->where('branch_id', $branch->id)->where('quantity_on_hand', '<>', 0)->pluck('product_id');

        return Product::query()
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $withStock))
            ->when($categoryId, fn ($q, $c) => $q->where('category_id', $c))
            ->orderBy('name')->get();
    }

    /** @param  Collection<int, Product>  $products */
    private function snapshot(StockCount $count, Branch $branch, Collection $products): void
    {
        $stocks = InventoryStock::query()->withoutGlobalScopes()->where('branch_id', $branch->id)->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');

        foreach ($products as $product) {
            $stock = $stocks->get($product->id);
            (new StockCountItem)->forceFill([
                'stock_count_id' => $count->id,
                'product_id' => $product->id,
                'system_quantity' => $stock->quantity_on_hand ?? 0,
                'unit_cost' => $stock !== null && $stock->quantity_on_hand > 0 ? $stock->average_cost : $product->cost_price,
            ])->save();
        }
    }

    /** Re-reads the expected quantities when counting starts, in case stock moved since the draft was made. */
    private function refreshSnapshot(StockCount $count, Branch $branch): void
    {
        $items = $count->items()->get();
        $stocks = InventoryStock::query()->withoutGlobalScopes()->where('branch_id', $branch->id)->whereIn('product_id', $items->pluck('product_id'))->get()->keyBy('product_id');

        foreach ($items as $item) {
            $stock = $stocks->get($item->product_id);
            $item->forceFill(['system_quantity' => $stock->quantity_on_hand ?? 0])->save();
        }
    }

    /** @param  list<string>  $expected */
    private function lock(StockCount $count, array $expected): StockCount
    {
        /** @var StockCount $locked */
        $locked = StockCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();

        if (! in_array($locked->status, $expected, true)) {
            throw ValidationException::withMessages(['count' => __('This count has already moved on. Reload the page.')]);
        }

        return $locked;
    }

    private function authorizeCounter(User $actor, StockCount $count): void
    {
        abort_unless($actor->can('inventory.count') && $actor->canAccessBranch($count->branch_id), 403);
    }
}
