<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Models\Question;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminQuestionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CategorySeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->is_admin = true;
        $this->admin->save();

        $importer = app(QuestionImporter::class);

        // Three football drafts, one crypto draft, one live football question.
        $importer->import([
            $this->row('football', 'easy', 'Draft football one?'),
            $this->row('football', 'medium', 'Draft football two?'),
            $this->row('football', 'hard', 'Draft football three?'),
            $this->row('crypto', 'easy', 'Draft crypto one?'),
        ], QuestionSource::Own, null, QuestionStatus::Draft);

        $importer->import([$this->row('football', 'easy', 'Live football one?')], QuestionSource::Own);

        Sanctum::actingAs($this->admin);
    }

    private function row(string $category, string $difficulty, string $question): array
    {
        return [
            'category' => $category,
            'difficulty' => $difficulty,
            'question' => $question,
            'correct' => 'Right',
            'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'],
            'explanation' => 'Because.',
        ];
    }

    private function draftIds(): array
    {
        return Question::where('status', 'draft')->orderBy('id')->pluck('id')->all();
    }

    // ---- who can get in ------------------------------------------------

    public function test_ordinary_players_cannot_use_the_admin_api(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/questions')->assertForbidden()->assertJsonPath('error', 'forbidden');
        $this->getJson('/api/admin/stats')->assertForbidden();
        $this->postJson('/api/admin/questions/bulk-status', ['ids' => [1], 'status' => 'published'])->assertForbidden();
    }

    public function test_the_user_payload_tells_the_app_who_is_an_admin(): void
    {
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.is_admin', true);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.is_admin', false);
    }

    // ---- looking at questions -----------------------------------------

    public function test_lists_drafts_by_default_with_the_correct_answer_marked(): void
    {
        $response = $this->getJson('/api/admin/questions')->assertOk();

        $response->assertJsonCount(4, 'data')->assertJsonPath('meta.total', 4);

        $first = $response->json('data.0');
        $this->assertSame('draft', $first['status']);
        $this->assertCount(4, $first['options']);
        $this->assertCount(1, array_filter($first['options'], fn ($o) => $o['is_correct']));
    }

    public function test_can_filter_by_status_category_difficulty_and_text(): void
    {
        $this->getJson('/api/admin/questions?status=published')->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/questions?category=crypto')->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/questions?category=football&difficulty=3')->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/questions?search=football%20two')->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/questions?search=nothing-matches')->assertJsonCount(0, 'data');
    }

    public function test_stats_count_questions_per_category_and_status(): void
    {
        $rows = collect($this->getJson('/api/admin/stats')->assertOk()->json('data'));

        $count = fn (string $category, string $status) => (int) $rows->first(
            fn ($r) => $r['category'] === $category && $r['status'] === $status
        )['total'];

        $this->assertSame(3, $count('football', 'draft'));
        $this->assertSame(1, $count('football', 'published'));
        $this->assertSame(1, $count('crypto', 'draft'));
    }

    // ---- approving and rejecting --------------------------------------

    public function test_approving_drafts_puts_them_into_the_game(): void
    {
        // Football has one live question to start with.
        $before = collect($this->getJson('/api/categories')->json('data'))->firstWhere('slug', 'football');
        $this->assertSame(1, $before['questions_count']);

        $ids = array_slice($this->draftIds(), 0, 2);

        $this->postJson('/api/admin/questions/bulk-status', ['ids' => $ids, 'status' => 'published'])
            ->assertOk()
            ->assertJsonPath('data.updated', 2);

        $after = collect($this->getJson('/api/categories')->json('data'))->firstWhere('slug', 'football');
        $this->assertSame(3, $after['questions_count']);
    }

    public function test_drafts_and_rejected_questions_are_never_served_to_players(): void
    {
        // Crypto only has a draft. A player must not be able to start a round on it.
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/sessions/start', ['category' => 'crypto'])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'no_questions');

        // Reject the only live football question: that category empties out too.
        Sanctum::actingAs($this->admin);
        $live = Question::where('status', 'published')->value('id');
        $this->postJson('/api/admin/questions/bulk-status', ['ids' => [$live], 'status' => 'retired'])->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/sessions/start', ['category' => 'football'])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'no_questions');
    }

    public function test_bulk_status_rejects_a_bad_status(): void
    {
        $this->postJson('/api/admin/questions/bulk-status', ['ids' => [1], 'status' => 'deleted'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    // ---- editing -------------------------------------------------------

    public function test_can_edit_text_difficulty_explanation_and_the_correct_answer(): void
    {
        $question = Question::with('options')->where('body', 'Draft football one?')->firstOrFail();
        $options = $question->options->map(fn ($o) => [
            'id' => $o->id,
            'body' => $o->is_correct ? 'Fixed right answer' : $o->body,
            'is_correct' => (bool) $o->is_correct,
        ])->all();

        $this->patchJson("/api/admin/questions/{$question->id}", [
            'body' => 'Reworded football question?',
            'difficulty' => 3,
            'explanation' => 'A better explanation.',
            'options' => $options,
        ])
            ->assertOk()
            ->assertJsonPath('data.body', 'Reworded football question?')
            ->assertJsonPath('data.difficulty', 3)
            ->assertJsonPath('data.explanation', 'A better explanation.');

        $this->assertDatabaseHas('question_options', ['question_id' => $question->id, 'body' => 'Fixed right answer', 'is_correct' => true]);
        $this->assertSame(sha1('reworded football question?'), $question->fresh()->fingerprint);
    }

    public function test_can_move_the_correct_answer_to_a_different_option(): void
    {
        $question = Question::with('options')->where('body', 'Draft football one?')->firstOrFail();
        $newCorrect = $question->options->firstWhere('is_correct', false);

        $options = $question->options->map(fn ($o) => [
            'id' => $o->id,
            'body' => $o->body,
            'is_correct' => $o->id === $newCorrect->id,
        ])->all();

        $this->patchJson("/api/admin/questions/{$question->id}", ['options' => $options])->assertOk();

        $this->assertEquals($newCorrect->id, $question->options()->where('is_correct', true)->value('id'));
        $this->assertSame(1, $question->options()->where('is_correct', true)->count());
    }

    public function test_edit_must_keep_exactly_one_correct_answer(): void
    {
        $question = Question::with('options')->where('body', 'Draft football one?')->firstOrFail();

        $twoCorrect = $question->options->map(fn ($o) => ['id' => $o->id, 'body' => $o->body, 'is_correct' => true])->all();
        $this->patchJson("/api/admin/questions/{$question->id}", ['options' => $twoCorrect])
            ->assertUnprocessable()->assertJsonValidationErrors('options');

        $noneCorrect = $question->options->map(fn ($o) => ['id' => $o->id, 'body' => $o->body, 'is_correct' => false])->all();
        $this->patchJson("/api/admin/questions/{$question->id}", ['options' => $noneCorrect])
            ->assertUnprocessable()->assertJsonValidationErrors('options');
    }

    public function test_edit_rejects_repeated_options_and_foreign_option_ids(): void
    {
        $question = Question::with('options')->where('body', 'Draft football one?')->firstOrFail();

        $same = $question->options->map(fn ($o) => ['id' => $o->id, 'body' => 'Same', 'is_correct' => (bool) $o->is_correct])->all();
        $this->patchJson("/api/admin/questions/{$question->id}", ['options' => $same])
            ->assertUnprocessable()->assertJsonValidationErrors('options');

        $other = Question::with('options')->where('body', 'Draft football two?')->firstOrFail();
        $foreign = $other->options->map(fn ($o) => ['id' => $o->id, 'body' => $o->body, 'is_correct' => (bool) $o->is_correct])->all();
        $this->patchJson("/api/admin/questions/{$question->id}", ['options' => $foreign])
            ->assertUnprocessable()->assertJsonValidationErrors('options');
    }

    public function test_edit_rejects_text_that_another_question_already_uses(): void
    {
        $question = Question::where('body', 'Draft football one?')->firstOrFail();

        $this->patchJson("/api/admin/questions/{$question->id}", ['body' => 'draft FOOTBALL two?'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');
    }

    public function test_keeping_the_same_text_is_not_a_clash(): void
    {
        $question = Question::where('body', 'Draft football one?')->firstOrFail();

        $this->patchJson("/api/admin/questions/{$question->id}", ['body' => 'Draft football one?', 'difficulty' => 2])
            ->assertOk()
            ->assertJsonPath('data.difficulty', 2);
    }

    // ---- making an admin ----------------------------------------------

    public function test_admin_make_command_grants_and_revokes_access(): void
    {
        $player = User::factory()->create(['email' => 'boss@example.com']);

        $this->artisan('admin:make', ['email' => 'boss@example.com'])->assertSuccessful();
        $this->assertTrue($player->fresh()->is_admin);

        $this->artisan('admin:make', ['email' => 'boss@example.com', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($player->fresh()->is_admin);
    }

    public function test_admin_make_command_fails_for_an_unknown_email(): void
    {
        $this->artisan('admin:make', ['email' => 'nobody@example.com'])->assertFailed();
    }
}
