<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repair_jobs', function (Blueprint $table) {
            // Business details and receipt texts as they were when the device was received.
            $table->json('business_snapshot')->nullable()->after('branch_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('repair_jobs', fn (Blueprint $table) => $table->dropColumn('business_snapshot'));
    }
};
