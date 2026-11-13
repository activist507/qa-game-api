<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // In-app balance, in whole coin units. Only the Ledger service changes it.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('balance')->default(0);
        });

        // Every movement of money, one row each. user_id null is the house (dev fees).
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);                 // credit | stake | refund | prize | fee
            $table->bigInteger('amount');               // signed: negative takes money out
            $table->unsignedBigInteger('balance_after')->nullable();
            $table->string('ref_type', 20)->nullable(); // duel | room
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
            $table->index(['ref_type', 'ref_id']);
        });

        // Small admin-editable settings (room size limits).
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
            $table->timestamps();
        });

        Schema::table('duels', function (Blueprint $table) {
            $table->unsignedBigInteger('stake')->default(0);   // each player's stake
            $table->unsignedBigInteger('fee')->default(0);     // paid to the house when settled
        });

        Schema::table('duel_queue_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('stake')->default(0);   // already taken from the balance while waiting
        });

        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained();
            $table->unsignedBigInteger('stake');
            $table->unsignedSmallInteger('min_players');       // copied from the settings when the room opens
            $table->unsignedSmallInteger('max_players');
            $table->string('status', 12)->default('open');     // open | running | settled | cancelled
            $table->timestamp('fill_deadline_at');
            $table->foreignId('tournament_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('pool')->default(0);
            $table->unsignedBigInteger('fee')->default(0);
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'stake']);
        });

        Schema::create('room_players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('final_rank')->nullable();
            $table->unsignedBigInteger('payout')->default(0);
            $table->timestamps();

            $table->unique(['room_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_players');
        Schema::dropIfExists('rooms');
        Schema::table('duel_queue_entries', fn (Blueprint $t) => $t->dropColumn('stake'));
        Schema::table('duels', fn (Blueprint $t) => $t->dropColumn(['stake', 'fee']));
        Schema::dropIfExists('settings');
        Schema::dropIfExists('ledger_entries');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('balance'));
    }
};
