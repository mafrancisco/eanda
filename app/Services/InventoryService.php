<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\User;
use App\Support\MovingAverage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The only writer of `inventory_stocks` and `inventory_movements`.
 *
 * Every change locks the stock row, updates the on-hand quantity and the moving average cost,
 * and appends a ledger line that names the document behind it. All of it happens in one
 * transaction, so a failed caller leaves nothing behind. When one operation touches several
 * products, call move() in ascending product id order so concurrent requests lock rows in the
 * same order and cannot deadlock.
 */
class InventoryService
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @param  int  $quantity  signed: positive adds stock, negative removes it
     * @param  string|null  $unitCost  required when stock comes in. Outgoing stock leaves at the current average cost.
     * @param  bool  $allowNegative  the caller asks to let the balance go below zero. It still needs the
     *                               inventory.allow-negative permission and the branch setting.
     *
     * @throws InsufficientStockException
     */
    public function move(
        User $actor,
        Branch $branch,
        Product $product,
        MovementType $type,
        int $quantity,
        Model $reference,
        ?string $unitCost = null,
        ?string $notes = null,
        bool $allowNegative = false,
    ): InventoryMovement {
        $this->validate($branch, $product, $type, $quantity, $reference, $unitCost);

        return DB::transaction(fn (): InventoryMovement => $this->apply(
            $actor, $branch, $product, $this->lockedStock($branch, $product), $type, $quantity, $reference, $unitCost, $notes, $allowNegative,
        ));
    }

    /**
     * Brings the on-hand quantity to exactly `$target`, for a physical count. The difference is worked
     * out while the stock row is locked, so a sale at the same moment cannot skew it. Stock found
     * comes in at the current average cost (or the catalog cost when nothing was on hand).
     *
     * @return array{movement: InventoryMovement|null, change: int} `change` is the signed difference, zero when nothing differs
     */
    public function setOnHand(User $actor, Branch $branch, Product $product, int $target, Model $reference, ?string $notes = null): array
    {
        if ($target < 0) {
            throw new InvalidArgumentException('A counted quantity cannot be negative.');
        }

        return DB::transaction(function () use ($actor, $branch, $product, $target, $reference, $notes): array {
            $stock = $this->lockedStock($branch, $product);
            $change = $target - $stock->quantity_on_hand;

            if ($change === 0) {
                return ['movement' => null, 'change' => 0];
            }

            $cost = null;
            if ($change > 0) {
                $cost = $stock->quantity_on_hand > 0 && bccomp(MovingAverage::num((string) $stock->average_cost), '0', 4) > 0
                    ? (string) $stock->average_cost
                    : MovingAverage::round(MovingAverage::num((string) $product->cost_price), MovingAverage::COST_SCALE);
            }

            $this->validate($branch, $product, MovementType::CountAdjustment, $change, $reference, $cost);

            return ['movement' => $this->apply($actor, $branch, $product, $stock, MovementType::CountAdjustment, $change, $reference, $cost, $notes, false), 'change' => $change];
        });
    }

    /** Writes one movement against a stock row the caller already holds locked. */
    private function apply(
        User $actor,
        Branch $branch,
        Product $product,
        InventoryStock $stock,
        MovementType $type,
        int $quantity,
        Model $reference,
        ?string $unitCost,
        ?string $notes,
        bool $allowNegative,
    ): InventoryMovement {
        $onHand = $stock->quantity_on_hand;
        $newBalance = $onHand + $quantity;

        if ($newBalance < 0 && ! $this->mayGoNegative($actor, $branch, $allowNegative)) {
            throw new InsufficientStockException($product->name, $onHand, abs($quantity));
        }

        $average = (string) $stock->average_cost;
        if ($quantity > 0) {
            /** @var numeric-string $unitCost */
            $unitCost = MovingAverage::round((string) $unitCost, MovingAverage::COST_SCALE);
            $newAverage = MovingAverage::next($onHand, $average, $quantity, $unitCost);
        } else {
            $unitCost = $average;
            $newAverage = $average;
        }

        $now = now();
        DB::table('inventory_stocks')->where('id', $stock->id)->update([
            'quantity_on_hand' => $newBalance,
            'average_cost' => $newAverage,
            'last_movement_at' => $now,
            'updated_at' => $now,
        ]);

        $movement = new InventoryMovement;
        $movement->forceFill([
            'organization_id' => $branch->organization_id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'movement_type' => $type,
            'quantity' => $quantity,
            'balance_after' => $newBalance,
            'unit_cost' => $unitCost,
            'total_cost' => MovingAverage::round(bcmul(MovingAverage::num($quantity), MovingAverage::num($unitCost), 6), 2),
            'reference_type' => $reference->getMorphClass(),
            'reference_id' => $reference->getKey(),
            'notes' => $notes,
            'created_by' => $actor->id,
        ])->save();

        return $movement;
    }

    /** Units on hand in a branch, without locking. Zero when the product was never stocked there. */
    public function onHand(Branch $branch, Product $product): int
    {
        return (int) InventoryStock::query()->withoutGlobalScopes()
            ->where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity_on_hand');
    }

    /** Current average cost in a branch, or the catalog cost price when it was never stocked there. */
    public function averageCost(Branch $branch, Product $product): string
    {
        $stock = InventoryStock::query()->withoutGlobalScopes()
            ->where('branch_id', $branch->id)->where('product_id', $product->id)->first();

        return $stock !== null && $stock->quantity_on_hand > 0 ? (string) $stock->average_cost : MovingAverage::round((string) $product->cost_price, MovingAverage::COST_SCALE);
    }

    private function validate(Branch $branch, Product $product, MovementType $type, int $quantity, Model $reference, ?string $unitCost): void
    {
        if ($quantity === 0) {
            throw new InvalidArgumentException('A stock movement needs a quantity other than zero.');
        }

        $direction = $type->direction();
        if ($direction !== 0 && ($quantity <=> 0) !== $direction) {
            throw new InvalidArgumentException("{$type->value} must be ".($direction > 0 ? 'positive' : 'negative').'.');
        }

        if (! $reference->exists) {
            throw new LogicException('A stock movement needs the saved document that caused it.');
        }

        if ($product->organization_id !== $branch->organization_id) {
            throw new InvalidArgumentException('The product and the branch belong to different organizations.');
        }

        if ($quantity > 0 && ($unitCost === null || ! is_numeric($unitCost) || bccomp($unitCost, '0', 6) < 0)) {
            throw new InvalidArgumentException('Stock coming in needs a unit cost of zero or more.');
        }
    }

    /** Finds or creates the stock row and locks it for the rest of the transaction. */
    private function lockedStock(Branch $branch, Product $product): InventoryStock
    {
        $find = fn () => InventoryStock::query()->withoutGlobalScopes()
            ->where('branch_id', $branch->id)->where('product_id', $product->id);

        if (! $find()->exists()) {
            // INSERT IGNORE would deadlock when two processes create the same row: each takes a shared
            // lock on the duplicate key, then both wait to upgrade it. ON DUPLICATE KEY UPDATE takes the
            // exclusive lock straight away, so the second process just waits for the first to commit.
            DB::table('inventory_stocks')->upsert([[
                'organization_id' => $branch->organization_id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'quantity_on_hand' => 0,
                'quantity_reserved' => 0,
                'average_cost' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['branch_id', 'product_id'], ['updated_at']);
        }

        return $find()->lockForUpdate()->firstOrFail();
    }

    private function mayGoNegative(User $actor, Branch $branch, bool $requested): bool
    {
        return $requested
            && $actor->can('inventory.allow-negative')
            && (bool) $this->settings->branch($branch)['allow_negative_stock'];
    }
}
