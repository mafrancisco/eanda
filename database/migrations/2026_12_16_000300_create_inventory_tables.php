<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4a: suppliers, stock, the append-only movement ledger, adjustments, transfers,
 * physical counts, purchase orders, receipts and supplier payments.
 *
 * Quantities are whole units. Average cost keeps 4 decimals so the moving average does not
 * drift. Money totals stay DECIMAL(x,2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('email')->nullable();
            $table->string('address', 500)->nullable();
            $table->string('payment_terms', 100)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'code']);
            $table->index(['organization_id', 'name']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreign('supplier_id')->references('id')->on('suppliers')->cascadeOnUpdate()->nullOnDelete();
        });

        Schema::create('supplier_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('supplier_sku', 60)->nullable();
            $table->decimal('last_cost', 14, 2)->default(0);
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->timestamps();

            $table->unique(['supplier_id', 'product_id']);
        });

        Schema::create('inventory_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->integer('quantity_on_hand')->default(0);
            $table->unsignedInteger('quantity_reserved')->default(0);
            $table->decimal('average_cost', 14, 4)->default(0);
            $table->timestamp('last_movement_at')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'product_id']);
            $table->index(['organization_id', 'product_id']);
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('movement_type', 30);
            $table->integer('quantity');
            $table->integer('balance_after');
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('total_cost', 14, 2);
            // Every movement points at the document that caused it (rule 9). Both are required.
            $table->string('reference_type', 120);
            $table->unsignedBigInteger('reference_id');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['branch_id', 'product_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
            $table->index('movement_type');
        });
        DB::statement('ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_quantity_not_zero CHECK (quantity <> 0)');

        foreach (['UPDATE', 'DELETE'] as $operation) {
            $name = 'inventory_movements_no_'.strtolower($operation);
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$name} BEFORE {$operation} ON inventory_movements
                FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'inventory_movements is append-only'
            SQL);
        }

        Schema::table('repair_parts', function (Blueprint $table) {
            $table->foreign('inventory_movement_id')->references('id')->on('inventory_movements')->cascadeOnUpdate()->restrictOnDelete();
        });

        Schema::create('inventory_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('adjustment_number', 40);
            $table->string('reason', 20);
            $table->string('status', 20)->default('pending');
            $table->foreignId('requested_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'adjustment_number']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('inventory_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('adjustment_id')->constrained('inventory_adjustments')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->integer('quantity_change');
            $table->decimal('unit_cost', 14, 4)->default(0);
        });

        Schema::create('inventory_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('transfer_number', 40);
            // restrictOnUpdate: MySQL rejects a CHECK on a column whose foreign key cascades updates.
            $table->foreignId('from_branch_id')->constrained('branches')->restrictOnUpdate()->restrictOnDelete();
            // restrictOnUpdate: MySQL rejects a CHECK on a column whose foreign key cascades updates.
            $table->foreignId('to_branch_id')->constrained('branches')->restrictOnUpdate()->restrictOnDelete();
            $table->string('status', 20)->default('requested');
            $table->foreignId('requested_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('released_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('has_discrepancy')->default(false);
            $table->timestamp('discrepancy_resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'transfer_number']);
            $table->index(['from_branch_id', 'status']);
            $table->index(['to_branch_id', 'status']);
        });
        DB::statement('ALTER TABLE inventory_transfers ADD CONSTRAINT inventory_transfers_branches_differ CHECK (from_branch_id <> to_branch_id)');

        Schema::create('inventory_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfer_id')->constrained('inventory_transfers')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedInteger('quantity_requested');
            $table->unsignedInteger('quantity_released')->default(0);
            $table->unsignedInteger('quantity_received')->default(0);
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->string('discrepancy_note', 500)->nullable();

            $table->unique(['transfer_id', 'product_id']);
        });

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('count_number', 40);
            $table->string('status', 20)->default('draft');
            $table->foreignId('started_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'count_number']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->integer('system_quantity');
            $table->integer('counted_quantity')->nullable();
            $table->integer('variance')->default(0);
            $table->decimal('unit_cost', 14, 4)->default(0);

            $table->unique(['stock_count_id', 'product_id']);
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('po_number', 40);
            $table->foreignId('supplier_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('status', 30)->default('draft');
            $table->timestamp('ordered_at')->nullable();
            $table->date('expected_at')->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('tax_total', 14, 2)->default(0);
            $table->decimal('grand_total', 14, 2)->default(0);
            $table->decimal('amount_paid', 14, 2)->default(0);
            $table->string('payment_status', 20)->default('unpaid');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->json('supplier_snapshot')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'po_number']);
            $table->index(['supplier_id', 'status']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedInteger('quantity_ordered');
            $table->unsignedInteger('quantity_received')->default(0);
            $table->decimal('unit_cost', 14, 2);
            $table->decimal('line_total', 14, 2);

            $table->unique(['purchase_order_id', 'product_id']);
        });

        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('receipt_number', 40);
            $table->foreignId('purchase_order_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('received_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('received_at')->useCurrent();
            $table->string('supplier_invoice_no', 60)->nullable();
            // Direct receipts (no purchase order) must say why stock came in.
            $table->string('reason', 500)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'receipt_number']);
            $table->index(['branch_id', 'received_at']);
        });

        Schema::create('purchase_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_receipt_id')->constrained()->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 14, 4);
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            // A method code until the payment_methods table arrives in Phase 4b.
            $table->string('method', 30);
            $table->decimal('amount', 14, 2);
            $table->timestamp('paid_at')->useCurrent();
            $table->string('reference_no', 80)->nullable();
            $table->foreignId('paid_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['supplier_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::table('repair_parts', function (Blueprint $table) {
            $table->dropForeign(['inventory_movement_id']);
        });

        DB::unprepared('DROP TRIGGER IF EXISTS inventory_movements_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_movements_no_delete');

        foreach ([
            'supplier_payments', 'purchase_receipt_items', 'purchase_receipts', 'purchase_order_items', 'purchase_orders',
            'stock_count_items', 'stock_counts', 'inventory_transfer_items', 'inventory_transfers',
            'inventory_adjustment_items', 'inventory_adjustments', 'inventory_movements', 'inventory_stocks', 'supplier_products',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['supplier_id']);
        });
        Schema::dropIfExists('suppliers');
    }
};
