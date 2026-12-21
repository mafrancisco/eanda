<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_stocks', function (Blueprint $table) {
            // Set when staff were told this product is at or below its reorder level. Cleared once it is restocked.
            $table->timestamp('low_stock_notified_at')->nullable()->after('last_movement_at');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_stocks', function (Blueprint $table) {
            $table->dropColumn('low_stock_notified_at');
        });
    }
};
