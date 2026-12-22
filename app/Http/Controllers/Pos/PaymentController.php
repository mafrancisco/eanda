<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\PaymentService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** A later payment on a transaction that still has a balance. The rules live in PaymentService. */
class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    public function store(Request $request, Transaction $transaction): RedirectResponse
    {
        $user = $request->user();
        // Who may see the transaction decides who may pay it.
        abort_unless($user->can('transactions.void') || $transaction->cashier_id === $user->id, 404);

        $data = $request->validate([
            'payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('organization_id', $user->organization_id)->where('is_active', true)],
            'amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'tendered' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'reference_no' => ['nullable', 'string', 'max:80'],
        ]);
        $method = PaymentMethod::query()->whereKey($data['payment_method_id'])->firstOrFail();

        $payment = $this->payments->record($user, $transaction, $method, $data['amount'], $data['tendered'] ?? null, $data['reference_no'] ?? null);

        $change = $payment->change_given !== null && Money::of((string) $payment->change_given)->isPositive() ? __(' Change: :change.', ['change' => $payment->change_given]) : '';
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payment :number recorded.', ['number' => $payment->payment_number]).$change]);

        return back();
    }
}
