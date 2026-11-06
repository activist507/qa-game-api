<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->integer('duel_rating')->default(1000);
            $table->unsignedInteger('duels_won')->default(0);
            $table->unsignedInteger('duels_lost')->default(0);
            $table->unsignedInteger('duels_drawn')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['duel_rating', 'duels_won', 'duels_lost', 'duels_drawn']);
        });
    }
};
