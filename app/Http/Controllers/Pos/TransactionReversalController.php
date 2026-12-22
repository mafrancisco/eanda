<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\TransactionReversalService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Voids and refunds. Anyone who can see a transaction may ask. What lets it through is an approver
 * with the right permission typing their own username and password. The checks live in the service.
 */
class TransactionReversalController extends Controller
{
    public function __construct(private readonly TransactionReversalService $reversals) {}

    public function void(Request $request, Transaction $transaction): RedirectResponse
    {
        $this->visible($request, $transaction);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'stock_disposition' => ['required', 'in:restock,damage'],
            'authorizer' => ['nullable', 'array'],
            'authorizer.username' => ['nullable', 'string', 'max:100'],
            'authorizer.password' => ['nullable', 'string', 'max:255'],
        ]);

        $this->reversals->void($request->user(), $transaction, $data['reason'], $data['stock_disposition'], $data['authorizer'] ?? []);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transaction voided.')]);

        return back();
    }

    public function refund(Request $request, Transaction $transaction): RedirectResponse
    {
        $this->visible($request, $transaction);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'items' => ['nullable', 'array', 'max:100'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'items.*.disposition' => ['nullable', 'in:restock,damage'],
            'overpayment' => ['nullable', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'authorizer' => ['nullable', 'array'],
            'authorizer.username' => ['nullable', 'string', 'max:100'],
            'authorizer.password' => ['nullable', 'string', 'max:255'],
        ]);

        $refunds = $this->reversals->refund($request->user(), $transaction, $data['items'] ?? [], $data['overpayment'] ?? null, $data['reason'], $data['authorizer'] ?? []);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Refund :number recorded.', ['number' => $refunds[0]->refund_number ?? ''])]);

        return back();
    }

    private function visible(Request $request, Transaction $transaction): void
    {
        $user = $request->user();

        abort_unless(
            Transaction::query()->when(! $user->can('transactions.void'), fn (Builder $q) => $q->where('cashier_id', $user->id))->whereKey($transaction->id)->exists(),
            404,
        );
    }
}
