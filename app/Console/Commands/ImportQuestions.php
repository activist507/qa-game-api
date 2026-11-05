<?php

namespace App\Console\Commands;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Services\QuestionImporter;
use Illuminate\Console\Command;
use JsonException;

class ImportQuestions extends Command
{
    protected $signature = 'questions:import
        {file : Path to a JSON file (a list of questions, or an Open Trivia DB response)}
        {--category= : Put every row in this category slug, ignoring the file\'s own category}
        {--source=import : Where the questions came from: own or import}
        {--draft : Import as drafts so they can be reviewed before going live}';

    protected $description = 'Import questions into the question bank from a JSON file';

    public function handle(QuestionImporter $importer): int
    {
        $path = $this->argument('file');

        if (! is_file($path)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        $source = QuestionSource::tryFrom((string) $this->option('source'));
        if (! $source) {
            $this->error('--source must be "own" or "import".');

            return self::FAILURE;
        }

        try {
            $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error('Invalid JSON: '.$e->getMessage());

            return self::FAILURE;
        }

        // Open Trivia DB wraps rows in {"response_code": 0, "results": [...]}
        $rows = is_array($data) && isset($data['results']) ? $data['results'] : $data;
        if (! is_array($rows)) {
            $this->error('Expected a JSON list of questions.');

            return self::FAILURE;
        }

        $result = $importer->import(
            $rows,
            $source,
            $this->option('category') ?: null,
            $this->option('draft') ? QuestionStatus::Draft : QuestionStatus::Published,
        );

        $this->info("Created: {$result['created']}   Skipped duplicates: {$result['skipped']}   Rejected: ".count($result['errors']));

        foreach ($result['errors'] as $index => $message) {
            $this->warn("  row {$index}: {$message}");
        }

        return self::SUCCESS;
    }
}
