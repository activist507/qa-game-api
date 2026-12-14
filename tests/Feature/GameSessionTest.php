<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\GameSession;
use App\Models\QuestionOption;
use App\Models\SessionAnswer;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GameSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // Badge rewards have their own tests (AchievementTest); here they would blur the points assertions.
        config(['game.achievements' => []]);

        // Freeze the clock so every timing assertion is exact.
        $this->freezeTime();

        $this->seed(CategorySeeder::class);
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    // ---- helpers -------------------------------------------------------

    /** Fill the football category with easy / medium / hard questions. */
    private function bank(int $easy, int $medium = 0, int $hard = 0, string $category = 'football'): void
    {
        $rows = [];
        foreach (['easy' => $easy, 'medium' => $medium, 'hard' => $hard] as $difficulty => $count) {
            for ($i = 1; $i <= $count; $i++) {
                $rows[] = [
                    'category' => $category,
                    'difficulty' => $difficulty,
                    'question' => "{$category} {$difficulty} question {$i}?",
                    'correct' => 'Right',
                    'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'],
                    'explanation' => 'Because.',
                ];
            }
        }

        app(QuestionImporter::class)->import($rows, QuestionSource::Own);
    }

    /** @return array<string, mixed> the session state */
    private function startRound(string $category = 'football'): array
    {
        $response = $this->postJson('/api/sessions/start', ['category' => $category]);
        $response->assertCreated();

        return $response->json('data');
    }

    private function answer(array $state, string $which): TestResponse
    {
        $questionId = $state['question']['id'];

        $option = QuestionOption::where('question_id', $questionId)
            ->where('is_correct', $which === 'correct')
            ->firstOrFail();

        return $this->postJson("/api/sessions/{$state['id']}/answer", [
            'question_id' => $questionId,
            'option_id' => $option->id,
        ]);
    }

    // ---- starting ------------------------------------------------------

    public function test_start_serves_one_shuffled_question_without_the_answer(): void
    {
        $this->bank(8);

        $response = $this->postJson('/api/sessions/start', ['category' => 'football']);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.time_remaining_ms', 60000)
            ->assertJsonPath('data.score', 0)
            ->assertJsonCount(4, 'data.question.options');

        // Neither the correct flag nor the explanation may leak before answering.
        $this->assertStringNotContainsString('is_correct', $response->getContent());
        $this->assertStringNotContainsString('explanation', $response->getContent());
    }

    public function test_answer_key_lets_the_browser_check_a_pick_instantly(): void
    {
        $this->bank(8);
        $state = $this->startRound();
        $q = $state['question'];

        $this->assertNotEmpty($q['answer_salt']);
        // Hashing each option the way the browser does finds exactly one match: the correct one.
        $matches = collect($q['options'])->filter(fn ($o) => hash('sha256', "{$q['answer_salt']}:{$q['id']}:{$o['id']}") === $q['answer_key']);
        $this->assertCount(1, $matches);
        $this->assertTrue((bool) QuestionOption::findOrFail($matches->first()['id'])->is_correct);

        // The next question, served with the answer, carries its own key.
        $next = $this->answer($state, 'correct')->json('data.session.question');
        $this->assertNotSame($q['answer_key'], $next['answer_key']);
    }

    public function test_answer_key_can_be_switched_off(): void
    {
        config(['game.instant_feedback' => 'off']);
        $this->bank(8);

        $q = $this->startRound()['question'];

        $this->assertArrayNotHasKey('answer_key', $q);
        $this->assertArrayNotHasKey('answer_salt', $q);
    }

    public function test_cannot_start_in_an_unknown_category(): void
    {
        $this->postJson('/api/sessions/start', ['category' => 'cooking'])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'unknown_category');
    }

    public function test_cannot_start_in_a_category_with_no_questions(): void
    {
        $this->postJson('/api/sessions/start', ['category' => 'crypto'])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'no_questions');

        $this->assertDatabaseCount('game_sessions', 0);
    }

    public function test_only_one_round_at_a_time(): void
    {
        $this->bank(8);
        $first = $this->startRound();

        $this->postJson('/api/sessions/start', ['category' => 'football'])
            ->assertStatus(409)
            ->assertJsonPath('error', 'round_in_progress')
            ->assertJsonPath('session.id', $first['id']);
    }

    public function test_an_abandoned_round_is_closed_when_the_player_starts_again(): void
    {
        $this->bank(8);
        $first = $this->startRound();

        $this->travel(61)->seconds();

        $second = $this->startRound();

        $this->assertNotSame($first['id'], $second['id']);
        $this->assertSame('finished', GameSession::find($first['id'])->status->value);
        $this->assertSame('time_up', GameSession::find($first['id'])->end_reason->value);
    }

    public function test_active_round_can_be_resumed_with_the_same_question_and_order(): void
    {
        $this->bank(8);
        $started = $this->startRound();

        $this->travel(10)->seconds();

        $resumed = $this->getJson('/api/sessions/active')->assertOk()->json('data');

        $this->assertSame($started['id'], $resumed['id']);
        $this->assertSame($started['question'], $resumed['question']);
        $this->assertSame(50000, $resumed['time_remaining_ms']);
    }

    public function test_active_returns_null_when_there_is_no_round(): void
    {
        $this->getJson('/api/sessions/active')->assertOk()->assertJsonPath('data', null);
    }

    // ---- scoring and the clock ----------------------------------------

    public function test_correct_answer_adds_time_and_points(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        $this->travel(5)->seconds();
        $response = $this->answer($state, 'correct')->assertOk();

        $response->assertJsonPath('data.result.correct', true)
            ->assertJsonPath('data.result.points_awarded', 10)
            ->assertJsonPath('data.result.time_delta_ms', 2000)
            ->assertJsonPath('data.result.explanation', 'Because.')
            ->assertJsonPath('data.session.score', 10)
            ->assertJsonPath('data.session.streak', 1)
            // 60s - 5s spent + 2s bonus
            ->assertJsonPath('data.session.time_remaining_ms', 57000);

        $this->assertFalse(SessionAnswer::first()->flagged);
    }

    public function test_wrong_answer_costs_time_and_resets_the_streak(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        $this->travel(5)->seconds();
        $state = $this->answer($state, 'correct')->json('data.session');

        $this->travel(2)->seconds();
        $response = $this->answer($state, 'wrong')->assertOk();

        $response->assertJsonPath('data.result.correct', false)
            ->assertJsonPath('data.result.points_awarded', 0)
            ->assertJsonPath('data.result.time_delta_ms', -3000)
            ->assertJsonPath('data.session.streak', 0)
            ->assertJsonPath('data.session.score', 10)
            // 57s - 2s spent - 3s penalty
            ->assertJsonPath('data.session.time_remaining_ms', 52000);
    }

    public function test_combo_multiplier_rises_every_three_correct_answers(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        // Answers 1-3 are x1, the 4th is x2: 10 + 10 + 10 + 20
        foreach ([10, 10, 10, 20] as $expected) {
            $this->travel(1)->seconds();
            $response = $this->answer($state, 'correct')->assertOk();
            $response->assertJsonPath('data.result.points_awarded', $expected);
            $state = $response->json('data.session');
        }

        $this->assertSame(50, $state['score']);
        $this->assertSame(2, $state['multiplier']);
    }

    public function test_points_double_in_the_final_ten_seconds(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        $this->travel(52)->seconds(); // 8s left
        $this->answer($state, 'correct')->assertOk()
            ->assertJsonPath('data.result.sudden_death', true)
            ->assertJsonPath('data.result.points_awarded', 20);
    }

    public function test_difficulty_ramps_up_as_the_player_gets_answers_right(): void
    {
        $this->bank(8, 8);
        $state = $this->startRound();

        $difficulties = [$state['question']['difficulty']];
        for ($i = 0; $i < 5; $i++) {
            $this->travel(1)->seconds();
            $state = $this->answer($state, 'correct')->json('data.session');
            $difficulties[] = $state['question']['difficulty'];
        }

        // Five correct answers move the player from easy (1) to medium (2).
        $this->assertSame([1, 1, 1, 1, 1, 2], $difficulties);
    }

    // ---- the round ending ---------------------------------------------

    public function test_an_answer_after_time_is_up_ends_the_round_and_does_not_score(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        $this->travel(61)->seconds();
        $response = $this->answer($state, 'correct')->assertOk();

        $response->assertJsonPath('data.result', null)
            ->assertJsonPath('data.session.status', 'finished')
            ->assertJsonPath('data.session.end_reason', 'time_up')
            ->assertJsonPath('data.session.score', 0);

        $this->assertDatabaseCount('session_answers', 0);
    }

    public function test_a_wrong_answer_that_drains_the_bank_ends_the_round(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        $this->travel(58)->seconds(); // 2s left, penalty is 3s
        $this->answer($state, 'wrong')->assertOk()
            ->assertJsonPath('data.session.status', 'finished')
            ->assertJsonPath('data.session.end_reason', 'time_up');
    }

    public function test_round_ends_when_every_question_has_been_answered(): void
    {
        $this->bank(2);
        $state = $this->startRound();

        $this->travel(1)->seconds();
        $state = $this->answer($state, 'correct')->json('data.session');

        $this->travel(1)->seconds();
        $this->answer($state, 'correct')->assertOk()
            ->assertJsonPath('data.session.status', 'finished')
            ->assertJsonPath('data.session.end_reason', 'pool_exhausted')
            ->assertJsonPath('data.session.score', 20);

        $this->assertSame(20, $this->user->fresh()->xp);
    }

    public function test_finishing_pays_xp_and_points_exactly_once(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        foreach (range(1, 3) as $_) {
            $this->travel(1)->seconds();
            $state = $this->answer($state, 'correct')->json('data.session');
        }

        $this->postJson("/api/sessions/{$state['id']}/finish")
            ->assertOk()
            ->assertJsonPath('data.status', 'finished')
            ->assertJsonPath('data.end_reason', 'quit')
            ->assertJsonPath('data.xp_awarded', 30)
            ->assertJsonPath('data.points_awarded', 3);

        // Calling it again must not pay a second time.
        $this->postJson("/api/sessions/{$state['id']}/finish")->assertOk();

        $user = $this->user->fresh();
        $this->assertSame(30, $user->xp);
        $this->assertSame(3, $user->points);
        $this->assertSame(1, $user->level);
    }

    public function test_enough_xp_raises_the_level(): void
    {
        $this->user->forceFill(['xp' => 90])->save();

        $this->bank(8);
        $state = $this->startRound();

        foreach (range(1, 3) as $_) {
            $this->travel(1)->seconds();
            $state = $this->answer($state, 'correct')->json('data.session');
        }
        $this->postJson("/api/sessions/{$state['id']}/finish")->assertOk();

        // 90 + 30 = 120 XP, past the 100 needed for level 2.
        $this->assertSame(2, $this->user->fresh()->level);
    }

    // ---- cheating and mistakes ----------------------------------------

    public function test_the_same_question_cannot_be_answered_twice(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        $this->travel(1)->seconds();
        $this->answer($state, 'correct')->assertOk();

        // Replaying the first question is rejected, so it cannot be farmed.
        $this->answer($state, 'correct')
            ->assertStatus(409)
            ->assertJsonPath('error', 'stale_question');

        $this->assertDatabaseCount('session_answers', 1);
    }

    public function test_an_option_from_another_question_is_rejected(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        $foreign = QuestionOption::where('question_id', '!=', $state['question']['id'])->firstOrFail();

        $this->postJson("/api/sessions/{$state['id']}/answer", [
            'question_id' => $state['question']['id'],
            'option_id' => $foreign->id,
        ])->assertUnprocessable()->assertJsonPath('error', 'invalid_option');
    }

    public function test_impossibly_fast_answers_are_flagged(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        // No time has passed: 0ms is faster than anyone can read and click.
        $this->answer($state, 'correct')->assertOk();

        $this->assertTrue(SessionAnswer::first()->flagged);
    }

    public function test_players_cannot_touch_each_others_rounds(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        Sanctum::actingAs(User::factory()->create());

        $this->answer($state, 'correct')->assertNotFound();
        $this->postJson("/api/sessions/{$state['id']}/finish")->assertNotFound();
    }

    public function test_answering_a_finished_round_is_rejected(): void
    {
        $this->bank(8);
        $state = $this->startRound();

        $this->postJson("/api/sessions/{$state['id']}/finish")->assertOk();

        $this->answer($state, 'correct')
            ->assertStatus(409)
            ->assertJsonPath('error', 'round_over');
    }
}
