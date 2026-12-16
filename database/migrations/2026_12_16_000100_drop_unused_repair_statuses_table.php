<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Status labels and colors are code-defined in the RepairStatus enum, so the table that was
 * meant to make them editable was never used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('repair_statuses');
    }

    public function down(): void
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
    }
};
