<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4b: payment methods, transactions and their lines, payments, refunds, voids, cash
 * drawers, the append-only cash ledger, and expenses.
 *
 * Money is DECIMAL(14,2). Line unit cost keeps 4 decimals like the stock ledger. Tax and the
 * cashier discount limit come from organization settings (group "sales"), so there are no
 * tax_rates or discount_rules tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name', 60);
            // cash drives the drawer. Everything else is shown separately at close.
            $table->string('type', 20);
            $table->boolean('requires_reference')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('cash_drawers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->date('business_date');
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_balance', 14, 2);
            $table->decimal('expected_cash', 14, 2)->nullable();
            $table->decimal('counted_cash', 14, 2)->nullable();
            $table->decimal('variance', 14, 2)->nullable();
            $table->string('status', 20)->default('open');
            $table->string('close_note', 500)->nullable();
            $table->foreignId('reconciled_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('reconciled_at')->nullable();
            $table->string('reconcile_note', 500)->nullable();
            $table->timestamps();

            // One open drawer per cashier per branch. NULL for closed drawers, and NULLs never collide.
            $table->string('open_key', 40)->nullable()->virtualAs("CASE WHEN status = 'open' THEN CONCAT(branch_id, '-', cashier_id) END")->unique();
            $table->index(['branch_id', 'business_date']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('transaction_number', 40);
            // repair, parts_sale, accessories_sale, service, package, misc
            $table->string('type', 20);
            // open (a repair still being billed), completed, voided
            $table->string('status', 20);
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('repair_job_id')->nullable()->constrained('repair_jobs')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('cash_drawer_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('transacted_at');
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_total', 14, 2)->default(0);
            $table->decimal('tax_total', 14, 2)->default(0);
            $table->decimal('grand_total', 14, 2)->default(0);
            $table->decimal('amount_paid', 14, 2)->default(0);
            $table->decimal('refunded_total', 14, 2)->default(0);
            $table->decimal('balance', 14, 2)->default(0);
            // Sum of line costs at the moment of sale. Null cost is never assumed to be zero in reports.
            $table->decimal('total_cost', 14, 2)->default(0);
            $table->string('discount_reason', 255)->nullable();
            $table->foreignId('discount_authorized_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->json('customer_snapshot')->nullable();
            $table->json('branch_snapshot')->nullable();
            $table->json('business_snapshot')->nullable();
            $table->unsignedSmallInteger('reprint_count')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'transaction_number']);
            $table->unique('repair_job_id');
            $table->index(['organization_id', 'branch_id', 'transacted_at']);
            $table->index('customer_id');
            $table->index('status');
            $table->index(['cashier_id', 'transacted_at']);
        });

        Schema::table('repair_jobs', function (Blueprint $table) {
            $table->foreign('transaction_id')->references('id')->on('transactions')->cascadeOnUpdate()->restrictOnDelete();
        });

        Schema::create('transaction_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('transaction_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            // product, service, package, charge (a free-text line)
            $table->string('item_type', 20);
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('service_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('service_packages')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('description');
            $table->string('sku_snapshot', 60)->nullable();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 14, 2);
            $table->decimal('unit_cost', 14, 4)->nullable();
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('line_total', 14, 2);
            // The first stock movement this line caused. A package may cause several, all pointing back at the line.
            $table->foreignId('inventory_movement_id')->nullable()->constrained('inventory_movements')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamps();

            $table->index('transaction_id');
            $table->index('product_id');
            $table->index('service_id');
        });

        Schema::table('repair_parts', function (Blueprint $table) {
            $table->foreign('transaction_item_id')->references('id')->on('transaction_items')->cascadeOnUpdate()->nullOnDelete();
        });
        Schema::table('repair_labor', function (Blueprint $table) {
            $table->foreign('transaction_item_id')->references('id')->on('transaction_items')->cascadeOnUpdate()->nullOnDelete();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('payment_number', 40);
            $table->foreignId('transaction_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            // What counts toward the bill. The change handed back is not part of it.
            $table->decimal('amount', 14, 2);
            $table->decimal('tendered', 14, 2)->nullable();
            $table->decimal('change_given', 14, 2)->nullable();
            $table->string('reference_no', 80)->nullable();
            $table->timestamp('paid_at');
            $table->foreignId('received_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('cash_drawer_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            // payment, down_payment (taken at intake), balance (taken at release)
            $table->string('kind', 20)->default('payment');
            // posted, or reversed once a void has refunded it
            $table->string('status', 20)->default('posted');
            $table->timestamps();

            $table->unique(['organization_id', 'payment_number']);
            $table->index('transaction_id');
            $table->index(['branch_id', 'paid_at']);
            $table->index('payment_method_id');
        });
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_positive CHECK (amount > 0)');

        Schema::create('transaction_voids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('transaction_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('reason', 500);
            // restock puts sold goods back on the shelf. damage writes them off.
            $table->string('stock_disposition', 20)->default('restock');
            $table->foreignId('authorized_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('voided_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('voided_at');
            $table->timestamps();

            $table->unique('transaction_id');
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('refund_number', 40);
            $table->foreignId('transaction_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('transaction_void_id')->nullable()->constrained('transaction_voids')->cascadeOnUpdate()->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('reason', 500);
            $table->foreignId('authorized_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('refunded_at');
            $table->foreignId('cash_drawer_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'refund_number']);
            $table->index('transaction_id');
        });
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_amount_positive CHECK (amount > 0)');

        Schema::create('refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('transaction_item_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            // The value of the returned units, tax included.
            $table->decimal('amount', 14, 2);
            $table->string('stock_disposition', 20)->default('restock');
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('name', 80);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('expense_number', 40);
            $table->foreignId('expense_category_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('expense_date');
            $table->string('payee', 120);
            $table->string('description', 500)->nullable();
            $table->foreignId('payment_method_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('cash_drawer_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('receipt_path')->nullable();
            // posted, or voided with a reason
            $table->string('status', 20)->default('posted');
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'expense_number']);
            $table->index(['branch_id', 'expense_date']);
        });
        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_amount_positive CHECK (amount > 0)');

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('cash_drawer_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            // opening, sale, cash_in, cash_out, expense, refund, supplier_payment, adjustment
            $table->string('type', 20);
            $table->string('direction', 3);
            $table->decimal('amount', 14, 2);
            $table->foreignId('payment_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('expense_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['cash_drawer_id', 'created_at']);
        });
        DB::statement('ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_amount_positive CHECK (amount > 0)');
        DB::statement("ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_direction CHECK (direction IN ('in', 'out'))");

        foreach (['UPDATE', 'DELETE'] as $operation) {
            $name = 'cash_movements_no_'.strtolower($operation);
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$name} BEFORE {$operation} ON cash_movements
                FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cash_movements is append-only'
            SQL);
        }

        // Every existing organization gets the standard payment methods and expense categories.
        $now = now();
        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            DB::table('payment_methods')->insert(array_map(
                fn (array $m) => [...$m, 'organization_id' => $organizationId, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                [
                    ['code' => 'cash', 'name' => 'Cash', 'type' => 'cash', 'requires_reference' => false, 'sort_order' => 1],
                    ['code' => 'gcash', 'name' => 'GCash', 'type' => 'ewallet', 'requires_reference' => true, 'sort_order' => 2],
                    ['code' => 'maya', 'name' => 'Maya', 'type' => 'ewallet', 'requires_reference' => true, 'sort_order' => 3],
                    ['code' => 'bank_transfer', 'name' => 'Bank transfer', 'type' => 'bank', 'requires_reference' => true, 'sort_order' => 4],
                ],
            ));
            DB::table('expense_categories')->insert(array_map(
                fn (string $name) => ['organization_id' => $organizationId, 'name' => $name, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['Rent', 'Utilities', 'Supplies', 'Salaries', 'Transport', 'Repairs and maintenance', 'Other'],
            ));
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS cash_movements_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS cash_movements_no_delete');

        Schema::table('repair_labor', fn (Blueprint $table) => $table->dropForeign(['transaction_item_id']));
        Schema::table('repair_parts', fn (Blueprint $table) => $table->dropForeign(['transaction_item_id']));
        Schema::table('repair_jobs', fn (Blueprint $table) => $table->dropForeign(['transaction_id']));

        foreach ([
            'cash_movements', 'expenses', 'expense_categories', 'refund_items', 'refunds', 'transaction_voids',
            'payments', 'transaction_items', 'transactions', 'cash_drawers', 'payment_methods',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
