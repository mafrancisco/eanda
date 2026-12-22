<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // The value of goods the customer gave back. It lowers what is owed without changing the total of the sale.
            $table->decimal('returned_total', 14, 2)->default(0)->after('refunded_total');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('returned_total');
        });
    }
};
