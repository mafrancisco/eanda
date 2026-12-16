<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_transfers', function (Blueprint $table) {
            $table->foreignId('discrepancy_resolved_by')->nullable()->after('discrepancy_resolved_at')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('resolution_note', 500)->nullable()->after('discrepancy_resolved_by');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discrepancy_resolved_by');
            $table->dropColumn('resolution_note');
        });
    }
};
