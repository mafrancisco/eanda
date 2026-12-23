<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Outstanding balances (dashboard card, report, branch overview) read only transactions that still owe money.
        Schema::table('transactions', function (Blueprint $table) {
            $table->index(['organization_id', 'branch_id', 'balance'], 'transactions_org_branch_balance_index');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex('transactions_org_branch_balance_index');
        });
    }
};
