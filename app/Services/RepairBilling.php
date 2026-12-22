<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\RepairStatus;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\RepairJob;
use App\Models\RepairLabor;
use App\Models\RepairPart;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\TransactionVoid;
use App\Models\User;
use App\Support\Money;
use App\Support\MovingAverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The bill of one repair job. Each job owns one transaction. Its lines are the job's labor, charges
 * and parts (or the estimate while there are none), rebuilt whenever they change. Payments go through
 * PaymentService against that transaction, and the job keeps a cached copy of what was paid and what
 * is still owed.
 *
 * Every method that changes anything expects to run inside a database transaction with the job locked.
 */
class RepairBilling
{
    public function __construct(
        private readonly SaleCalculator $calculator,
        private readonly DocumentNumberService $numbers,
        private readonly SettingsService $settings,
        private readonly PaymentService $payments,
        private readonly AuditLogger $audit,
    ) {}

    /** The job's transaction, created on first use. */
    public function transactionFor(RepairJob $job): Transaction
    {
        if ($job->transaction_id !== null) {
            /** @var Transaction */
            return Transaction::withoutGlobalScopes()->whereKey($job->transaction_id)->lockForUpdate()->firstOrFail();
        }

        $branch = $job->branch()->withoutGlobalScopes()->firstOrFail();
        $transaction = new Transaction;
        $transaction->forceFill([
            'organization_id' => $job->organization_id,
            'branch_id' => $job->branch_id,
            'transaction_number' => $this->numbers->next(DocumentType::Transaction, $branch),
            'type' => 'repair',
            'status' => Transaction::OPEN,
            'customer_id' => $job->customer_id,
            // The person who received the device is the cashier of record for the bill.
            'cashier_id' => $job->received_by,
            'repair_job_id' => $job->id,
            'transacted_at' => $job->received_at,
            'subtotal' => '0.00', 'discount_total' => '0.00', 'tax_total' => '0.00', 'grand_total' => '0.00',
            'amount_paid' => '0.00', 'refunded_total' => '0.00', 'returned_total' => '0.00', 'balance' => '0.00', 'total_cost' => '0.00',
            'customer_snapshot' => $job->customer_snapshot,
            'branch_snapshot' => $job->branch_snapshot,
            'business_snapshot' => $job->business_snapshot,
        ])->save();

        $job->forceFill(['transaction_id' => $transaction->id])->saveQuietly();

        return $transaction;
    }

    /** Rebuilds the bill lines and totals from the job, then refreshes the job's cached amounts. */
    public function sync(RepairJob $job): Transaction
    {
        $transaction = $this->transactionFor($job);

        // A finished bill is never rewritten. Only the cached amounts are refreshed.
        if ($transaction->status === Transaction::OPEN) {
            $this->rebuild($job, $transaction);
        }

        $this->refreshJob($job, $transaction);

        return $transaction;
    }

    /**
     * Takes a down payment or a payment of the balance for a job.
     */
    public function takePayment(User $actor, RepairJob $job, PaymentMethod $method, string $amount, ?string $tendered, ?string $reference): Payment
    {
        return DB::transaction(function () use ($actor, $job, $method, $amount, $tendered, $reference): Payment {
            /** @var RepairJob $locked */
            $locked = RepairJob::withoutGlobalScopes()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            $status = RepairStatus::from($locked->status_code);

            if ($status === RepairStatus::Cancelled) {
                throw ValidationException::withMessages(['amount' => __('This job was cancelled.')]);
            }

            $transaction = $this->sync($locked);
            // Money taken before the device is ready is a down payment. At pickup it settles the balance.
            $kind = in_array($status, [RepairStatus::ReadyForPickup, RepairStatus::Released], true) ? 'balance' : 'down_payment';
            $payment = $this->payments->post($actor, $transaction, $method, $amount, $tendered, $reference, $kind);
            $this->refreshJob($locked, $transaction);

            return $payment;
        });
    }

    /** The device was handed over. The bill is final and counts as a sale from this moment. */
    public function complete(RepairJob $job): void
    {
        $transaction = $this->sync($job);

        if ($transaction->status === Transaction::OPEN) {
            $transaction->forceFill(['status' => Transaction::COMPLETED, 'transacted_at' => $job->released_at ?? now()])->save();
        }
    }

    /**
     * The job was cancelled, so its bill is void. Money already taken must be refunded first, because
     * a void with payments on it would leave the cash drawer unexplained.
     */
    public function cancel(User $actor, RepairJob $job): void
    {
        if ($job->transaction_id === null) {
            return;
        }

        $transaction = $this->transactionFor($job);
        if ($transaction->status !== Transaction::OPEN) {
            return;
        }
        if (Money::of((string) $transaction->amount_paid)->sub((string) $transaction->refunded_total)->isPositive()) {
            throw ValidationException::withMessages(['status' => __('Money was taken on this job. Refund it before cancelling.')]);
        }

        $void = new TransactionVoid;
        $void->forceFill([
            'organization_id' => $transaction->organization_id,
            'branch_id' => $transaction->branch_id,
            'transaction_id' => $transaction->id,
            'reason' => __('Repair job cancelled'),
            'stock_disposition' => 'restock',
            'authorized_by' => $actor->id,
            'voided_by' => $actor->id,
            'voided_at' => now(),
        ])->save();
        $transaction->forceFill(['status' => Transaction::VOIDED, 'balance' => '0.00'])->save();
        $this->refreshJob($job, $transaction);

        $this->audit->record('transaction.voided', $transaction, [], ['reason' => 'Repair job cancelled'], branchId: $transaction->branch_id, actor: $actor);
    }

    private function rebuild(RepairJob $job, Transaction $transaction): void
    {
        $sales = $this->settings->group($job->organization_id, 'sales');

        /** @var list<array{description: string, sku: string|null, quantity: int, unit_price: string, unit_cost: string|null, labor: int|null, part: int|null, product_id: int|null, service_id: int|null}> $lines */
        $lines = [];
        foreach (RepairLabor::withoutGlobalScopes()->where('repair_job_id', $job->id)->orderBy('id')->get() as $labor) {
            $lines[] = ['description' => $labor->description, 'sku' => null, 'quantity' => 1, 'unit_price' => (string) $labor->amount, 'unit_cost' => null, 'labor' => $labor->id, 'part' => null, 'product_id' => null, 'service_id' => $labor->service_id];
        }
        foreach (RepairPart::withoutGlobalScopes()->where('repair_job_id', $job->id)->where('status', 'consumed')->with('product:id,sku,name')->orderBy('id')->get() as $part) {
            $lines[] = [
                'description' => $part->product->name, 'sku' => $part->product->sku, 'quantity' => $part->quantity,
                'unit_price' => (string) $part->unit_price, 'unit_cost' => (string) $part->unit_cost, 'labor' => null, 'part' => $part->id,
                'product_id' => $part->product_id, 'service_id' => null,
            ];
        }
        // Until anything is recorded, the customer owes the estimate.
        if ($lines === [] && Money::of((string) $job->estimated_cost)->isPositive()) {
            $lines[] = ['description' => __('Repair (estimate)'), 'sku' => null, 'quantity' => 1, 'unit_price' => (string) $job->estimated_cost, 'unit_cost' => null, 'labor' => null, 'part' => null, 'product_id' => null, 'service_id' => null];
        }

        $totals = $this->calculator->calculate(
            array_map(fn (array $l) => ['unit_price' => $l['unit_price'], 'quantity' => $l['quantity']], $lines),
            null,
            (string) $sales['tax_rate'],
            (bool) $sales['prices_tax_inclusive'],
        );

        // Lines are replaced as a set. Labor and parts keep a pointer to their line.
        TransactionItem::withoutGlobalScopes()->where('transaction_id', $transaction->id)->delete();

        $cost = Money::zero();
        foreach ($lines as $i => $line) {
            $calc = $totals['lines'][$i];
            $item = new TransactionItem;
            $item->forceFill([
                'organization_id' => $transaction->organization_id,
                'branch_id' => $transaction->branch_id,
                'transaction_id' => $transaction->id,
                // Parts and catalog services keep a link to what they were, so reports can count them. Custom labor stays a charge.
                'item_type' => $line['part'] !== null ? 'product' : ($line['service_id'] !== null ? 'service' : ($line['labor'] !== null ? 'charge' : 'service')),
                'product_id' => $line['product_id'],
                'service_id' => $line['service_id'],
                'description' => $line['description'],
                'sku_snapshot' => $line['sku'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'unit_cost' => $line['unit_cost'],
                'discount_amount' => '0.00',
                'tax_rate' => $calc['tax_rate'],
                'tax_amount' => $calc['tax_amount'],
                'line_total' => $calc['line_total'],
            ])->save();

            if ($line['labor'] !== null) {
                RepairLabor::withoutGlobalScopes()->whereKey($line['labor'])->update(['transaction_item_id' => $item->id]);
            }
            if ($line['part'] !== null) {
                RepairPart::withoutGlobalScopes()->whereKey($line['part'])->update(['transaction_item_id' => $item->id]);
                $cost = $cost->add(Money::of(bcmul(MovingAverage::num((string) $line['unit_cost']), MovingAverage::num($line['quantity']), 6)));
            }
        }

        $transaction->forceFill([
            'subtotal' => $totals['subtotal'],
            'discount_total' => $totals['discount_total'],
            'tax_total' => $totals['tax_total'],
            'grand_total' => $totals['grand_total'],
            'total_cost' => (string) $cost,
        ]);
        $transaction->forceFill(['balance' => (string) $transaction->owing()])->save();
    }

    /** After a refund on a repair's bill, the job's cached amounts follow. */
    public function refreshFromTransaction(Transaction $transaction): void
    {
        if ($transaction->repair_job_id === null) {
            return;
        }

        $job = RepairJob::withoutGlobalScopes()->whereKey($transaction->repair_job_id)->first();
        if ($job !== null) {
            $this->refreshJob($job, $transaction);
        }
    }

    /** Copies what was paid and what is owed onto the job, where the repair screens read it. */
    private function refreshJob(RepairJob $job, Transaction $transaction): void
    {
        $net = Money::of((string) $transaction->amount_paid)->sub((string) $transaction->refunded_total);

        $job->forceFill([
            'down_payment' => (string) ($net->isPositive() ? $net : Money::zero()),
            'balance' => $transaction->status === Transaction::VOIDED ? '0.00' : (string) $transaction->balance,
        ])->saveQuietly();
    }
}
