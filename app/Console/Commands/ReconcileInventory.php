<?php

namespace App\Console\Commands;

use App\Support\MovingAverage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Proves the stock table still matches the movement ledger. It replays every movement in order,
 * with the same moving-average math the service uses, and reports any difference.
 */
class ReconcileInventory extends Command
{
    protected $signature = 'inventory:reconcile {--branch= : Check one branch id only}';

    protected $description = 'Compare stock quantities and average costs with the movement ledger';

    public function handle(): int
    {
        $problems = [];
        $checked = 0;
        $branch = $this->option('branch');

        $stocks = DB::table('inventory_stocks')->when($branch, fn ($q) => $q->where('branch_id', $branch))->orderBy('id');

        $stocks->chunkById(200, function ($chunk) use (&$problems, &$checked): void {
            foreach ($chunk as $stock) {
                $checked++;
                $onHand = 0;
                $average = '0.0000';
                $label = "branch {$stock->branch_id}, product {$stock->product_id}";

                $movements = DB::table('inventory_movements')
                    ->where('branch_id', $stock->branch_id)->where('product_id', $stock->product_id)
                    ->orderBy('id')->get(['id', 'quantity', 'balance_after', 'unit_cost']);

                foreach ($movements as $m) {
                    if ($m->quantity > 0) {
                        $average = MovingAverage::next($onHand, $average, $m->quantity, (string) $m->unit_cost);
                    }
                    $onHand += $m->quantity;

                    if ($m->balance_after !== $onHand) {
                        $problems[] = "{$label}: movement {$m->id} says balance {$m->balance_after}, the ledger adds up to {$onHand}.";
                    }
                }

                if ($stock->quantity_on_hand !== $onHand) {
                    $problems[] = "{$label}: stock shows {$stock->quantity_on_hand}, the ledger adds up to {$onHand}.";
                }

                if ($movements->isNotEmpty() && bccomp(MovingAverage::num((string) $stock->average_cost), MovingAverage::num($average), 4) !== 0) {
                    $problems[] = "{$label}: average cost is {$stock->average_cost}, replaying the ledger gives {$average}.";
                }
            }
        });

        // Ledger lines whose stock row is missing.
        DB::table('inventory_movements as m')
            ->leftJoin('inventory_stocks as s', fn ($j) => $j->on('s.branch_id', '=', 'm.branch_id')->on('s.product_id', '=', 'm.product_id'))
            ->whereNull('s.id')->when($branch, fn ($q) => $q->where('m.branch_id', $branch))
            ->select('m.branch_id', 'm.product_id')->distinct()->get()
            ->each(function ($row) use (&$problems): void {
                $problems[] = "branch {$row->branch_id}, product {$row->product_id}: movements exist but there is no stock row.";
            });

        if ($problems === []) {
            $this->info("Inventory matches the ledger ({$checked} stock rows checked).");

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }
        $this->error(count($problems).' problem(s) found.');

        return self::FAILURE;
    }
}
