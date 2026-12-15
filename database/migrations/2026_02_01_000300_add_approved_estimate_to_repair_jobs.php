<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repair_jobs', function (Blueprint $table) {
            // The estimate the customer last approved. Null until the first approval.
            $table->decimal('approved_estimate', 14, 2)->nullable()->after('estimated_cost');
        });
    }

    public function down(): void
    {
        Schema::table('repair_jobs', fn (Blueprint $table) => $table->dropColumn('approved_estimate'));
    }
};
