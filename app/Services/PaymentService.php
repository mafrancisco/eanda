<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes money against a transaction. Cash goes through the cashier's open drawer and writes a cash
 * movement. Everything else is traced to its method and reference. Amounts never change afterwards.
 */
class PaymentService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly CashDrawerService $drawers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Call inside the transaction that holds `$transaction` locked. Returns the payment and updates
     * the transaction's paid amount and balance.
     *
     * @param  string  $field  the form field that receives errors, so a payment inside a sale shows up on the right row
     */
    public function post(
        User $actor,
        Transaction $transaction,
        PaymentMethod $method,
        string $amount,
        ?string $tendered = null,
        ?string $reference = null,
        string $kind = 'payment',
        string $field = 'amount',
    ): Payment {
        abort_unless($actor->can('payments.accept') && $actor->canAccessBranch($transaction->branch_id), 403);

        if ($transaction->status === Transaction::VOIDED) {
            throw ValidationException::withMessages([$field => __('This transaction was voided.')]);
        }
        if (! $method->is_active || $method->organization_id !== $transaction->organization_id) {
            throw ValidationException::withMessages([$field => __('Choose an active payment method.')]);
        }

        $money = Money::of($amount);
        if (! $money->isPositive()) {
            throw ValidationException::withMessages([$field => __('Enter an amount above zero.')]);
        }
        $balance = Money::of((string) $transaction->grand_total)->sub((string) $transaction->amount_paid);
        if ($money->compare($balance) > 0) {
            throw ValidationException::withMessages([$field => __('That is more than the :balance still owed.', ['balance' => (string) $balance])]);
        }
        if ($method->requires_reference && blank($reference)) {
            throw ValidationException::withMessages([$field => __('Enter the :method reference number.', ['method' => $method->name])]);
        }

        $drawer = null;
        $change = null;
        if ($method->isCash()) {
            $drawer = $this->drawers->openFor($actor, $transaction->branch_id)
                ?? throw ValidationException::withMessages([$field => __('Open your cash drawer before taking cash.')]);
            $drawer = $this->drawers->lockOpen($drawer);

            $given = Money::of($tendered ?? (string) $money);
            if ($given->compare($money) < 0) {
                throw ValidationException::withMessages([$field => __('The cash handed over is less than the amount.')]);
            }
            $tendered = (string) $given;
            $change = (string) $given->sub($money);
        } else {
            $tendered = null;
        }

        $branch = Branch::query()->withoutGlobalScopes()->findOrFail($transaction->branch_id);
        $payment = new Payment;
        $payment->forceFill([
            'organization_id' => $transaction->organization_id,
            'branch_id' => $transaction->branch_id,
            'payment_number' => $this->numbers->next(DocumentType::Payment, $branch),
            'transaction_id' => $transaction->id,
            'payment_method_id' => $method->id,
            'amount' => (string) $money,
            'tendered' => $tendered,
            'change_given' => $change,
            'reference_no' => filled($reference) ? trim((string) $reference) : null,
            'paid_at' => now(),
            'received_by' => $actor->id,
            'cash_drawer_id' => $drawer?->id,
            'kind' => $kind,
            'status' => Payment::POSTED,
        ])->save();

        if ($drawer !== null) {
            $this->drawers->write($drawer, 'sale', 'in', $money, $actor, null, ['payment_id' => $payment->id]);
        }

        $paid = Money::of((string) $transaction->amount_paid)->add($money);
        $transaction->forceFill([
            'amount_paid' => (string) $paid,
            'balance' => (string) Money::of((string) $transaction->grand_total)->sub($paid),
        ])->save();

        $this->audit->record('payment.posted', $payment, [], [
            'payment_number' => $payment->payment_number, 'transaction' => $transaction->transaction_number,
            'method' => $method->code, 'amount' => (string) $money, 'kind' => $kind,
        ], branchId: $transaction->branch_id, actor: $actor);

        return $payment;
    }

    /** A payment taken on its own against an existing transaction, such as a later instalment. */
    public function record(User $actor, Transaction $transaction, PaymentMethod $method, string $amount, ?string $tendered, ?string $reference, string $kind = 'payment'): Payment
    {
        return DB::transaction(function () use ($actor, $transaction, $method, $amount, $tendered, $reference, $kind): Payment {
            /** @var Transaction $locked */
            $locked = Transaction::withoutGlobalScopes()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            return $this->post($actor, $locked, $method, $amount, $tendered, $reference, $kind);
        });
    }
}
