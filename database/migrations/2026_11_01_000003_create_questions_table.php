<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->unsignedTinyInteger('difficulty')->default(1); // 1 easy, 2 medium, 3 hard
            $table->text('explanation')->nullable();
            $table->string('source', 20)->default('own');          // own | import
            $table->string('status', 20)->default('published');     // draft | published | retired
            // sha1 of the normalised question text; stops the same question
            // entering twice, whichever file or source it came from.
            $table->string('fingerprint', 40)->unique();
            $table->timestamps();

            $table->index(['category_id', 'status', 'difficulty']);
        });

        Schema::create('question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->string('body', 255);
            $table->boolean('is_correct')->default(false);
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();

            $table->index('question_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_options');
        Schema::dropIfExists('questions');
    }
};
