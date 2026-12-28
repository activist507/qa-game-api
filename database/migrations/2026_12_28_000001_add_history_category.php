<?php

use App\Enums\QuestionSource;
use App\Models\Category;
use App\Services\QuestionImporter;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds History, with its questions, to a database that is already in use. The live server has no shell to
 * run a seeder in, but it does run migrations when it starts. A new, empty database gets History from the
 * seeders like every other category, so there is nothing to do there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Category::query()->doesntExist() || Category::where('slug', 'history')->exists()) {
            return;
        }

        Category::create([
            'slug' => 'history',
            'name' => 'History',
            'icon' => 'landmark',
            'description' => 'Empires, leaders, wars and turning points.',
            'is_active' => true,
        ]);

        $rows = json_decode(
            file_get_contents(database_path('seeders/data/history_questions.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        app(QuestionImporter::class)->import($rows, QuestionSource::Own);
    }

    public function down(): void
    {
        // Players may already have rounds in this category, so it is hidden rather than deleted.
        Category::where('slug', 'history')->update(['is_active' => false]);
    }
};
