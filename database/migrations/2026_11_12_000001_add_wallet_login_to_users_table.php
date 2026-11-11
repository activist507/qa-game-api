<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // A Solana address is 32-44 characters; unique so one wallet is one player.
            $table->string('wallet_address', 64)->nullable()->unique()->after('username');
            // Guests play solo only. Connecting a wallet turns a guest into a full player.
            $table->boolean('is_guest')->default(false)->after('wallet_address');
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['wallet_address']);
            $table->dropColumn(['wallet_address', 'is_guest']);
        });
    }
};
