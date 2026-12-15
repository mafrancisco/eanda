<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repair_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('code', 40);
            $table->string('label', 80);
            $table->string('color', 20)->default('gray');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_terminal')->default(false);
            $table->boolean('is_active')->default(true);

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('repair_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('tracking_number', 40);
            $table->foreignId('customer_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            // Foreign key is added with the transactions table in Phase 4b.
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->foreignId('original_repair_job_id')->nullable()->constrained('repair_jobs')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('received_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('technician_id')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('status_code', 40);
            $table->timestamp('received_at');
            $table->timestamp('estimated_completion_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->text('reported_problem');
            $table->text('device_condition')->nullable();
            $table->text('physical_damage')->nullable();
            $table->text('accessories_received')->nullable();
            $table->text('device_passcode')->nullable();
            $table->text('initial_diagnosis')->nullable();
            $table->decimal('estimated_cost', 14, 2)->default(0);
            $table->decimal('down_payment', 14, 2)->default(0);
            $table->decimal('balance', 14, 2)->default(0);
            $table->unsignedInteger('warranty_days')->default(0);
            $table->string('priority', 20)->default('normal');
            $table->json('customer_snapshot');
            $table->json('branch_snapshot');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'tracking_number']);
            $table->index(['organization_id', 'branch_id', 'status_code', 'received_at'], 'repair_jobs_board_index');
            $table->index(['technician_id', 'status_code']);
            $table->index('device_id');
        });

        Schema::create('repair_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('repair_job_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('previous_status', 40)->nullable();
            $table->string('new_status', 40);
            $table->foreignId('changed_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('remarks', 500)->nullable();
            $table->timestamp('created_at');

            $table->index(['repair_job_id', 'created_at']);
        });

        Schema::create('repair_diagnoses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('repair_job_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('technician_id')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->text('diagnosis');
            $table->text('procedure_notes')->nullable();
            $table->text('recommended_action')->nullable();
            $table->decimal('estimated_cost', 14, 2)->nullable();
            $table->timestamp('customer_approved_at')->nullable();
            $table->string('approval_note', 500)->nullable();
            $table->timestamps();

            $table->index('repair_job_id');
        });

        Schema::create('repair_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('repair_job_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 14, 2)->default(0);
            $table->decimal('unit_price', 14, 2)->default(0);
            // Foreign keys are added with transactions (4b) and inventory (4a).
            $table->unsignedBigInteger('transaction_item_id')->nullable();
            $table->string('status', 20)->default('consumed');
            $table->unsignedBigInteger('inventory_movement_id')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->timestamps();

            $table->index('repair_job_id');
            $table->index('product_id');
        });

        Schema::create('repair_labor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('repair_job_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('service_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('description');
            $table->decimal('amount', 14, 2);
            $table->string('kind', 20)->default('labor');
            $table->foreignId('technician_id')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedBigInteger('transaction_item_id')->nullable();
            $table->timestamps();

            $table->index('repair_job_id');
        });

        Schema::create('repair_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('repair_job_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->string('caption')->nullable();
            $table->string('stage', 20)->default('intake');
            $table->foreignId('uploaded_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamps();

            $table->index('repair_job_id');
        });

        Schema::create('repair_warranties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('repair_job_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('original_repair_job_id')->nullable()->constrained('repair_jobs')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->text('coverage');
            $table->text('conditions')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('voided_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['device_id', 'end_date']);
            $table->index(['organization_id', 'end_date']);
        });

        foreach (['UPDATE', 'DELETE'] as $operation) {
            $name = 'repair_status_histories_no_'.strtolower($operation);
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$name} BEFORE {$operation} ON repair_status_histories
                FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'repair_status_histories is append-only'
            SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS repair_status_histories_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS repair_status_histories_no_delete');

        foreach ([
            'repair_warranties', 'repair_photos', 'repair_labor', 'repair_parts', 'repair_diagnoses',
            'repair_status_histories', 'repair_jobs', 'repair_statuses',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
