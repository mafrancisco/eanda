<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repair_warranties', function (Blueprint $table) {
            // Set once front-desk staff were told this warranty is about to end. Cleared when it is extended.
            $table->timestamp('reminder_sent_at')->nullable()->after('voided_reason');
        });
    }

    public function down(): void
    {
        Schema::table('repair_warranties', function (Blueprint $table) {
            $table->dropColumn('reminder_sent_at');
        });
    }
};
