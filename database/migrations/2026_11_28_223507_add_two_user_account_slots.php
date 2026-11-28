<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $existingUsers = DB::table('users')->orderBy('id')->limit(3)->get(['id']);

        if ($existingUsers->count() > 2) {
            throw new RuntimeException('Cannot add the two-user limit while more than two users exist. Remove extra user accounts first.');
        }

        Schema::create('user_account_slots', function (Blueprint $table): void {
            $table->id();
        });

        DB::table('user_account_slots')->insert([
            ['id' => 1],
            ['id' => 2],
        ]);

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('account_slot_id')
                ->nullable()
                ->after('password')
                ->constrained('user_account_slots')
                ->restrictOnDelete();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->unique('account_slot_id');
        });

        foreach ($existingUsers as $index => $user) {
            DB::table('users')->where('id', $user->id)->update([
                'account_slot_id' => $index + 1,
            ]);
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('account_slot_id')->nullable(false)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['account_slot_id']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['account_slot_id']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('account_slot_id');
        });

        Schema::dropIfExists('user_account_slots');
    }
};
