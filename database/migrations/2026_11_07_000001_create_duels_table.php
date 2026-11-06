<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained();
            $table->string('status', 20)->default('active');   // active | finished

            // Shared clock. Both players' timers start at starts_at_ms (the end of the countdown).
            $table->unsignedBigInteger('starts_at_ms');
            $table->unsignedBigInteger('deadline_ms');         // hard stop for the whole duel

            // The same questions, in the same order, for both players.
            $table->json('question_ids');

            $table->foreignId('winner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'settled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duels');
    }
};
