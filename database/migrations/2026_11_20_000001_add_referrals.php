<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 12)->nullable()->unique();
            $table->foreignId('referred_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('referred_at')->nullable();
        });

        // One row per commission paid. The unique key makes paying the same game twice impossible.
        Schema::create('referral_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referred_id')->constrained('users')->cascadeOnDelete();
            $table->string('ref_type', 20);              // duel | room | tournament
            $table->unsignedBigInteger('ref_id');
            $table->unsignedBigInteger('fee_share');     // the house fee this friend's stake produced
            $table->unsignedBigInteger('amount');        // what the referrer earned from it
            $table->unsignedTinyInteger('percent');      // the rate at the time
            $table->timestamps();

            $table->unique(['referred_id', 'ref_type', 'ref_id']);
            $table->index(['referrer_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_commissions');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referred_by');
            $table->dropColumn(['referral_code', 'referred_at']);
        });
    }
};
