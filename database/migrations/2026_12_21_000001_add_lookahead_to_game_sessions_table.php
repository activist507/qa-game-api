<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_sessions', function (Blueprint $table) {
            // The question after the current one, sent to the browser in advance so it can show it
            // the moment an answer is tapped. Its clock only starts when that answer reaches the server.
            $table->unsignedBigInteger('next_question_id')->nullable();
            $table->json('next_option_order')->nullable();

            // Questions already used in this round, so picking a fresh one needs no extra query.
            // Null on rounds started before this column existed: then the answers table is read instead.
            $table->json('asked_question_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('game_sessions', function (Blueprint $table) {
            $table->dropColumn(['next_question_id', 'next_option_order', 'asked_question_ids']);
        });
    }
};
