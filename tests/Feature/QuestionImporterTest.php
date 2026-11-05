<?php

namespace Tests\Feature;

use App\Enums\Difficulty;
use App\Enums\QuestionSource;
use App\Models\Question;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuestionImporterTest extends TestCase
{
    use RefreshDatabase;

    private QuestionImporter $importer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
        $this->importer = app(QuestionImporter::class);
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'category' => 'crypto',
            'difficulty' => 'easy',
            'question' => 'Who created Bitcoin?',
            'correct' => 'Satoshi Nakamoto',
            'incorrect' => ['Vitalik Buterin', 'Charlie Lee', 'Hal Finney'],
        ], $overrides);
    }

    public function test_imports_our_own_format(): void
    {
        $result = $this->importer->import([$this->row()], QuestionSource::Own);

        $this->assertSame(1, $result['created']);

        $question = Question::with('options')->firstOrFail();
        $this->assertSame(Difficulty::Easy, $question->difficulty);
        $this->assertSame(QuestionSource::Own, $question->source);
        $this->assertCount(4, $question->options);
        $this->assertSame(1, $question->options->where('is_correct', true)->count());
        $this->assertSame('Satoshi Nakamoto', $question->options->firstWhere('is_correct', true)->body);
    }

    public function test_imports_open_trivia_db_format_and_decodes_html(): void
    {
        $result = $this->importer->import([[
            'category' => 'Entertainment: Film',
            'difficulty' => 'medium',
            'question' => 'What&#039;s the capital of &quot;Nigeria&quot;?',
            'correct_answer' => 'Abuja',
            'incorrect_answers' => ['Lagos', 'Kano', 'Port Harcourt'],
        ]], QuestionSource::Import, 'general-knowledge');

        $this->assertSame(1, $result['created']);
        $this->assertSame('What\'s the capital of "Nigeria"?', Question::firstOrFail()->body);
        $this->assertSame('general-knowledge', Question::firstOrFail()->category->slug);
        $this->assertSame(Difficulty::Medium, Question::firstOrFail()->difficulty);
    }

    public function test_skips_duplicates_regardless_of_case_or_source(): void
    {
        $this->importer->import([$this->row()], QuestionSource::Own);

        $result = $this->importer->import(
            [$this->row(['question' => 'WHO CREATED BITCOIN?'])],
            QuestionSource::Import
        );

        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, Question::count());
    }

    public function test_rejects_bad_rows_without_stopping_the_rest(): void
    {
        $result = $this->importer->import([
            $this->row(['question' => 'No wrong answers?', 'incorrect' => []]),
            $this->row(['question' => 'Mystery category?', 'category' => 'cooking']),
            $this->row(['question' => 'Repeated answers?', 'correct' => 'A', 'incorrect' => ['a', 'B']]),
            $this->row(['question' => 'A good one?']),
        ], QuestionSource::Own);

        $this->assertSame(1, $result['created']);
        $this->assertSame([0, 1, 2], array_keys($result['errors']));
        $this->assertStringContainsString('Unknown category', $result['errors'][1]);
    }
}
