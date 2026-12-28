<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Models\Category;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_every_category(): void
    {
        $this->seed(CategorySeeder::class);

        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonFragment(['slug' => 'crypto'])
            ->assertJsonFragment(['slug' => 'football'])
            ->assertJsonFragment(['slug' => 'history'])
            ->assertJsonFragment(['slug' => 'general-knowledge']);
    }

    public function test_inactive_categories_are_hidden(): void
    {
        $this->seed(CategorySeeder::class);
        Category::where('slug', 'crypto')->update(['is_active' => false]);

        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonMissing(['slug' => 'crypto']);
    }

    public function test_question_count_only_includes_published_questions(): void
    {
        $this->seed(CategorySeeder::class);
        $importer = app(QuestionImporter::class);

        $importer->import([
            ['category' => 'football', 'difficulty' => 'easy', 'question' => 'Live question?', 'correct' => 'Yes', 'incorrect' => ['No']],
        ], QuestionSource::Own);

        $importer->import([
            ['category' => 'football', 'difficulty' => 'easy', 'question' => 'Draft question?', 'correct' => 'Yes', 'incorrect' => ['No']],
        ], QuestionSource::Own, null, QuestionStatus::Draft);

        $football = collect($this->getJson('/api/categories')->json('data'))->firstWhere('slug', 'football');

        $this->assertSame(1, $football['questions_count']);
    }
}
