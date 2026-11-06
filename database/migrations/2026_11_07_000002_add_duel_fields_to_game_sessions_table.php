<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_sessions', function (Blueprint $table) {
            // Set for a player's run inside a duel. Solo rounds leave both empty.
            $table->foreignId('duel_id')->nullable()->constrained('duels')->nullOnDelete();
            $table->unsignedBigInteger('deadline_ms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('game_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('duel_id');
            $table->dropColumn('deadline_ms');
        });
    }
};
