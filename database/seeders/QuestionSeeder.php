<?php

namespace Database\Seeders;

use App\Enums\QuestionSource;
use App\Services\QuestionImporter;
use Illuminate\Database\Seeder;

class QuestionSeeder extends Seeder
{
    /** A small starter set so the game is playable in development. Your real bank goes in via questions:import. */
    public function run(QuestionImporter $importer): void
    {
        // Safe to run again: the importer skips questions that are already in the bank.
        foreach (['starter_questions', 'history_questions'] as $file) {
            $rows = json_decode(
                file_get_contents(database_path("seeders/data/{$file}.json")),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $importer->import($rows, QuestionSource::Own);
        }
    }
}
