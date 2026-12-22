<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\ImageUpload;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Money the shop spends. A cash expense comes out of the recorder's open drawer and writes a cash
 * movement. A mistake is voided with a reason. It is never deleted.
 */
class ExpenseService
{
    public const RECEIPT_DISK = 'local';

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly CashDrawerService $drawers,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{expense_category_id: int, amount: string, expense_date: string, payee: string, description?: string|null, payment_method_id: int}  $data
     */
    public function record(User $actor, Branch $branch, array $data, ?UploadedFile $receipt = null): Expense
    {
        abort_unless($actor->can('expenses.record') && $actor->canAccessBranch($branch), 403);

        $amount = Money::of($data['amount']);
        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount above zero.')]);
        }
        $limit = Money::of((string) $this->settings->get($branch->organization_id, 'sales.cashier_expense_limit', '500.00'));
        if (! $actor->can('expenses.approve') && $amount->compare($limit) > 0) {
            throw ValidationException::withMessages(['amount' => __('Expenses above :limit need a manager.', ['limit' => (string) $limit])]);
        }

        $category = ExpenseCategory::query()->where('is_active', true)->find($data['expense_category_id'])
            ?? throw ValidationException::withMessages(['expense_category_id' => __('Choose an active category.')]);
        $method = PaymentMethod::query()->where('is_active', true)->find($data['payment_method_id'])
            ?? throw ValidationException::withMessages(['payment_method_id' => __('Choose an active payment method.')]);

        $stored = null;

        try {
            return DB::transaction(function () use ($actor, $branch, $data, $amount, $category, $method, $receipt, &$stored): Expense {
                $drawer = null;
                if ($method->isCash()) {
                    $open = $this->drawers->openFor($actor, $branch->id)
                        ?? throw ValidationException::withMessages(['payment_method_id' => __('Open your cash drawer first. A cash expense is paid from it.')]);
                    $drawer = $this->drawers->lockOpen($open);
                    if ($amount->compare($this->drawers->expected($drawer)) > 0) {
                        throw ValidationException::withMessages(['amount' => __('There is only :cash in your drawer.', ['cash' => (string) $this->drawers->expected($drawer)])]);
                    }
                }

                $expense = new Expense;
                $expense->forceFill([
                    'organization_id' => $branch->organization_id,
                    'branch_id' => $branch->id,
                    'expense_number' => $this->numbers->next(DocumentType::Expense, $branch),
                    'expense_category_id' => $category->id,
                    'amount' => (string) $amount,
                    'expense_date' => $data['expense_date'],
                    'payee' => trim($data['payee']),
                    'description' => $data['description'] ?? null,
                    'payment_method_id' => $method->id,
                    'cash_drawer_id' => $drawer?->id,
                    'status' => Expense::POSTED,
                    'created_by' => $actor->id,
                    // An approver's own entries are approved by definition.
                    'approved_by' => $actor->can('expenses.approve') ? $actor->id : null,
                ])->save();

                if ($receipt !== null) {
                    $stored = ImageUpload::store($receipt, self::RECEIPT_DISK, "expenses/{$branch->organization_id}/{$expense->id}", 1600, 'receipt');
                    $expense->forceFill(['receipt_path' => $stored])->save();
                }
                if ($drawer !== null) {
                    $this->drawers->write($drawer, 'expense', 'out', $amount, $actor, $expense->expense_number, ['expense_id' => $expense->id]);
                }

                $this->audit->record('expense.recorded', $expense, [], [
                    'expense_number' => $expense->expense_number, 'amount' => (string) $amount, 'category' => $category->name, 'payee' => $expense->payee, 'method' => $method->code,
                ], branchId: $branch->id, actor: $actor);

                return $expense;
            });
        } catch (\Throwable $e) {
            if ($stored !== null) {
                Storage::disk(self::RECEIPT_DISK)->delete($stored);
            }

            throw $e;
        }
    }

    public function void(User $actor, Expense $expense, string $reason): Expense
    {
        abort_unless($actor->can('expenses.approve') && $actor->canAccessBranch($expense->branch_id), 403);

        return DB::transaction(function () use ($actor, $expense, $reason): Expense {
            /** @var Expense $locked */
            $locked = Expense::withoutGlobalScopes()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Expense::POSTED) {
                throw ValidationException::withMessages(['reason' => __('This expense is already voided.')]);
            }

            if ($locked->cash_drawer_id !== null) {
                // The cash goes back into the drawer it came from, which has to still be open. A closed drawer has been counted.
                $drawer = CashDrawer::withoutGlobalScopes()->findOrFail($locked->cash_drawer_id);
                if ($drawer->status !== CashDrawer::OPEN) {
                    throw ValidationException::withMessages(['reason' => __('The drawer this was paid from is already closed. Record the correction as cash in on an open drawer.')]);
                }
                $this->drawers->write($this->drawers->lockOpen($drawer), 'adjustment', 'in', Money::of((string) $locked->amount), $actor, __('Expense :number voided: :reason', ['number' => $locked->expense_number, 'reason' => $reason]), ['expense_id' => $locked->id]);
            }

            $locked->forceFill(['status' => Expense::VOIDED, 'void_reason' => $reason])->save();
            $this->audit->record('expense.voided', $locked, ['status' => Expense::POSTED], ['status' => Expense::VOIDED], $reason, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }
}
