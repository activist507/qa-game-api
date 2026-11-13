<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            // 0 stake = a free tournament with points prizes (the original behaviour).
            $table->unsignedBigInteger('stake')->default(0);
            // Players who must join before anyone can play. Copied from the admin settings when the tournament opens.
            $table->unsignedSmallInteger('min_players')->default(0);
            // 0 = no limit.
            $table->unsignedSmallInteger('max_players')->default(0);
            // Entry fees collected so far.
            $table->unsignedBigInteger('fee')->default(0);
        });

        Schema::table('tournament_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('prize_coins')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('tournament_entries', fn (Blueprint $t) => $t->dropColumn('prize_coins'));
        Schema::table('tournaments', fn (Blueprint $t) => $t->dropColumn(['stake', 'min_players', 'max_players', 'fee']));
    }
};
