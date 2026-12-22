<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\AuditLogger;
use App\Services\SettingsService;
use App\Support\ReceiptData;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Receipts and invoices. Opening the page prints nothing. The page tells the server when the browser
 * really prints, and the first real print is the original. Every later one is logged as a reprint and
 * carries a REPRINT mark.
 */
class TransactionPrintController extends Controller
{
    public const DOCUMENTS = ['receipt', 'invoice'];

    public const SIZES = ['58mm', '80mm', 'a4'];

    public function show(Request $request, Transaction $transaction, string $document, SettingsService $settings): View
    {
        abort_unless(in_array($document, self::DOCUMENTS, true), 404);
        $this->authorizeFor($request, $transaction);

        // An invoice is an A4 document unless someone asks for a different size.
        $default = $document === 'invoice' ? 'a4' : $settings->get($request->user()->organization, 'receipt.paper_size', '80mm');
        $size = $request->query('size') ?? $default;
        abort_unless(in_array($size, self::SIZES, true), 422, 'Unknown paper size.');

        return view('print.receipt', [
            'transaction' => $transaction,
            'document' => $document,
            'size' => $size,
            'title' => $document === 'invoice' ? 'Invoice' : 'Receipt',
            'reference' => $transaction->transaction_number,
            'sizeUrls' => array_combine(self::SIZES, array_map(fn (string $s) => route('transactions.print', [$transaction, $document, 'size' => $s]), self::SIZES)),
            'backUrl' => route('transactions.show', $transaction),
            'backLabel' => 'Back to transaction',
            'data' => ReceiptData::for($transaction),
            'canReprint' => $request->user()->can('transactions.reprint'),
        ]);
    }

    /** Called by the print page just before the browser prints. */
    public function printed(Request $request, Transaction $transaction, AuditLogger $audit): JsonResponse
    {
        $this->authorizeFor($request, $transaction);

        $reprint = DB::transaction(function () use ($transaction): bool {
            /** @var Transaction $locked */
            $locked = Transaction::withoutGlobalScopes()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if ($locked->first_printed_at === null) {
                $locked->forceFill(['first_printed_at' => now()])->save();

                return false;
            }

            $locked->forceFill(['reprint_count' => $locked->reprint_count + 1])->save();

            return true;
        });

        $audit->record($reprint ? 'transaction.reprinted' : 'transaction.printed', $transaction, [], ['transaction_number' => $transaction->transaction_number], branchId: $transaction->branch_id, actor: $request->user());

        return response()->json(['reprint' => $reprint]);
    }

    private function authorizeFor(Request $request, Transaction $transaction): void
    {
        $user = $request->user();
        $visible = Transaction::query()->when(! $user->can('transactions.void'), fn (Builder $q) => $q->where('cashier_id', $user->id))->whereKey($transaction->id)->exists();

        abort_unless($visible, 404);
        // The first print needs transactions.view (the route). A copy of one that was already printed needs the reprint right.
        abort_if($transaction->first_printed_at !== null && ! $user->can('transactions.reprint'), 403);
    }
}
