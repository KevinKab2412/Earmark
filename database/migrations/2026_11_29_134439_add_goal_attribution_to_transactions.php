<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignUlid('goal_id')->nullable()->after('transfer_pair_id')->constrained('goals')->nullOnDelete();
            $table->index(['goal_id', 'amount']);
        });

        Schema::getConnection()->statement(<<<'SQL'
            CREATE UNIQUE INDEX goals_one_active_savings_account
            ON goals (linked_account_id)
            WHERE type = 'save_up' AND status = 'active' AND linked_account_id IS NOT NULL
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::getConnection()->statement('DROP INDEX goals_one_active_savings_account');

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['goal_id', 'amount']);
            $table->dropConstrainedForeignId('goal_id');
        });
    }
};
