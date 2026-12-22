<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_drawers', function (Blueprint $table) {
            // Set once managers were told this closed drawer is still waiting for review.
            $table->timestamp('unreconciled_notified_at')->nullable()->after('reconcile_note');
        });
    }

    public function down(): void
    {
        Schema::table('cash_drawers', function (Blueprint $table) {
            $table->dropColumn('unreconciled_notified_at');
        });
    }
};
