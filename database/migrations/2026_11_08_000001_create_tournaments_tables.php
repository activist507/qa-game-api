<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tournaments', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);                       // daily | weekly | monthly
            $table->string('name');
            $table->foreignId('category_id')->constrained();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->json('question_ids');                     // the same questions, in the same order, for everyone
            $table->unsignedSmallInteger('max_attempts');
            $table->unsignedInteger('prize_pool');            // points
            $table->timestamp('settled_at')->nullable();      // set once ranks are final and prizes are paid
            $table->timestamps();

            $table->unique(['type', 'starts_at']);
            $table->index(['settled_at', 'ends_at']);
        });

        Schema::create('tournament_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->unsignedSmallInteger('attempts_used')->default(0);
            $table->unsignedInteger('best_score')->default(0);
            $table->unsignedSmallInteger('best_correct')->default(0);
            $table->foreignId('best_session_id')->nullable()->constrained('game_sessions')->nullOnDelete();
            $table->timestamp('best_at')->nullable();         // when the best score was set; earlier wins a tie

            $table->unsignedSmallInteger('final_rank')->nullable();
            $table->unsignedInteger('prize_points')->default(0);
            $table->timestamps();

            $table->unique(['tournament_id', 'user_id']);
            $table->index(['tournament_id', 'best_score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tournament_entries');
        Schema::dropIfExists('tournaments');
    }
};
