<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use App\Models\RepairJob;
use App\Services\RepairBilling;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** A down payment or a payment of the balance, taken from the job page. */
class RepairPaymentController extends Controller
{
    public function __construct(private readonly RepairBilling $billing) {}

    public function store(Request $request, RepairJob $repair): RedirectResponse
    {
        $user = $request->user();
        $this->authorize('view', $repair);
        abort_unless($user->can('payments.accept'), 403);

        $data = $request->validate([
            'payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('organization_id', $user->organization_id)->where('is_active', true)],
            'amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'tendered' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'reference_no' => ['nullable', 'string', 'max:80'],
        ]);
        $method = PaymentMethod::query()->whereKey($data['payment_method_id'])->firstOrFail();

        $payment = $this->billing->takePayment($user, $repair, $method, $data['amount'], $data['tendered'] ?? null, $data['reference_no'] ?? null);

        $change = $payment->change_given !== null && Money::of((string) $payment->change_given)->isPositive() ? __(' Change: :change.', ['change' => $payment->change_given]) : '';
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payment :number recorded.', ['number' => $payment->payment_number]).$change]);

        return back();
    }
}
