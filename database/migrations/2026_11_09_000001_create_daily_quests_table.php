<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_quests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('quest_date');                         // the player's "today", in the game's time zone
            $table->unsignedTinyInteger('slot');
            $table->string('type', 30);                         // key in config('game.quests.pool')
            $table->unsignedInteger('target');
            $table->unsignedInteger('reward_points');
            $table->unsignedInteger('progress')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'quest_date', 'slot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_quests');
    }
};
