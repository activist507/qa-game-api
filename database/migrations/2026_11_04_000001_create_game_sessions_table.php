<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained();

            $table->string('status', 20)->default('active');   // active | finished
            $table->string('end_reason', 30)->nullable();      // time_up | quit | pool_exhausted | round_cap

            // The clock. The bank is the time left at the moment the current
            // question was issued; the server works out what is left now by
            // subtracting (now - question_issued_at_ms). Client clocks are never used.
            $table->unsignedInteger('time_bank_ms');
            $table->unsignedBigInteger('question_issued_at_ms')->nullable();

            $table->foreignId('current_question_id')->nullable()->constrained('questions')->nullOnDelete();
            $table->json('current_option_order')->nullable();  // option ids in the order shown to the player

            $table->unsignedInteger('score')->default(0);
            $table->unsignedSmallInteger('streak')->default(0);
            $table->unsignedSmallInteger('best_streak')->default(0);
            $table->unsignedSmallInteger('correct_count')->default(0);
            $table->unsignedSmallInteger('wrong_count')->default(0);

            $table->unsignedInteger('xp_awarded')->default(0);
            $table->unsignedInteger('points_awarded')->default(0);

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('session_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chosen_option_id')->constrained('question_options')->cascadeOnDelete();

            $table->boolean('is_correct');
            $table->unsignedInteger('response_ms');     // measured by the server
            $table->unsignedSmallInteger('points_awarded')->default(0);
            $table->unsignedTinyInteger('multiplier')->default(1);
            $table->integer('time_delta_ms');           // + bonus or - penalty
            $table->unsignedInteger('bank_after_ms');
            $table->boolean('flagged')->default(false); // implausibly fast: review later
            $table->timestamps();

            // A question can only be answered once per round.
            $table->unique(['game_session_id', 'question_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_answers');
        Schema::dropIfExists('game_sessions');
    }
};
