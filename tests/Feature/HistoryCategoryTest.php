<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Models\Category;
use App\Models\Question;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HistoryCategoryTest extends TestCase
{
    use RefreshDatabase;

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_28_000001_add_history_category.php'))->up();
    }

    private function liveHistoryQuestions(): int
    {
        return Question::where('category_id', Category::where('slug', 'history')->value('id'))
            ->where('status', QuestionStatus::Published->value)->count();
    }

    public function test_deploying_adds_history_with_enough_questions_for_every_mode(): void
    {
        $this->seed(CategorySeeder::class);
        Category::where('slug', 'history')->delete(); // a database from before this release

        $this->runMigration();
        $this->runMigration(); // a second run changes nothing

        $this->assertSame(1, Category::where('slug', 'history')->count());
        $this->assertSame(40, $this->liveHistoryQuestions());
        $this->assertGreaterThanOrEqual(config('game.tournament.min_questions'), $this->liveHistoryQuestions());
    }

    public function test_an_empty_database_is_left_for_the_seeders(): void
    {
        $this->runMigration();

        $this->assertSame(0, Category::count());
    }

    public function test_seeding_twice_does_not_duplicate_questions(): void
    {
        $this->seed(DatabaseSeeder::class);
        $total = Question::count();
        $this->seed(DatabaseSeeder::class);

        $this->assertSame($total, Question::count());
        $this->assertSame(40, $this->liveHistoryQuestions());
    }
}
