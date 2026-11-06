<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duel_players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('duel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('game_session_id')->constrained('game_sessions')->cascadeOnDelete();
            $table->integer('rating_before');
            $table->integer('rating_after')->nullable();
            $table->string('outcome', 10)->nullable();          // win | loss | draw
            $table->timestamps();

            $table->unique(['duel_id', 'user_id']);
            $table->index('user_id');
        });

        // Players waiting for an opponent. One row per player at most.
        Schema::create('duel_queue_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained();
            $table->integer('rating');
            $table->timestamp('queued_at');
            $table->timestamp('last_seen_at');   // refreshed by polling; silent players are dropped
            $table->timestamps();

            $table->index('category_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duel_queue_entries');
        Schema::dropIfExists('duel_players');
    }
};
