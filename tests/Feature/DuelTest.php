<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\Duel;
use App\Models\GameSession;
use App\Models\QuestionOption;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DuelTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;
    private User $bo;

    protected function setUp(): void
    {
        parent::setUp();

        // Badge rewards have their own tests (AchievementTest); here they would blur the points assertions.
        config(['game.achievements' => []]);
        // These tests use plain users; the wallet gate has its own tests (WalletAuthTest).
        config(['game.require_wallet' => false]);

        $this->freezeTime();
        $this->seed(CategorySeeder::class);
        $this->bank(12, 24, 24);

        $this->ada = User::factory()->create(['username' => 'ada']);
        $this->bo = User::factory()->create(['username' => 'bo']);
    }

    // ---- helpers -------------------------------------------------------

    private function bank(int $easy, int $medium = 0, int $hard = 0): void
    {
        $rows = [];
        foreach (['easy' => $easy, 'medium' => $medium, 'hard' => $hard] as $difficulty => $count) {
            for ($i = 1; $i <= $count; $i++) {
                $rows[] = [
                    'category' => 'football',
                    'difficulty' => $difficulty,
                    'question' => "football {$difficulty} question {$i}?",
                    'correct' => 'Right',
                    'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'],
                    'explanation' => 'Because.',
                ];
            }
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);
    }

    private function as(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    /** Both players queue up and are matched. Returns the duel id. */
    private function matched(): int
    {
        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'football'])->assertOk();
        $id = $this->as($this->bo)->postJson('/api/duels/queue', ['category' => 'football'])
            ->assertOk()->json('data.duel.id');
        $this->assertNotNull($id, 'second player should be matched immediately');

        return $id;
    }

    private function startClocks(): void
    {
        $this->travel(5)->seconds();
    }

    private function currentQuestion(User $user, int $duelId): int
    {
        return (int) GameSession::where('user_id', $user->id)->where('duel_id', $duelId)->value('current_question_id');
    }

    private function answer(User $user, int $duelId, bool $correct): TestResponse
    {
        $question = $this->currentQuestion($user, $duelId);
        $option = QuestionOption::where('question_id', $question)->where('is_correct', $correct)->firstOrFail();

        return $this->as($user)->postJson("/api/duels/{$duelId}/answer", [
            'question_id' => $question,
            'option_id' => $option->id,
        ]);
    }

    private function leave(User $user, int $duelId): void
    {
        $this->as($user)->postJson("/api/duels/{$duelId}/leave")->assertOk();
    }

    // ---- queue and matching -------------------------------------------

    public function test_a_lone_player_waits_in_the_queue(): void
    {
        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'football'])
            ->assertOk()
            ->assertJsonPath('data.duel', null)
            ->assertJsonPath('data.queue.category', 'football')
            ->assertJsonPath('data.queue.rating', 1000)
            ->assertJsonPath('data.queue.rating_window', 150);
    }

    public function test_two_players_are_matched_and_both_see_the_same_duel(): void
    {
        $id = $this->matched();

        $this->as($this->ada)->getJson('/api/duels/active')
            ->assertOk()
            ->assertJsonPath('data.queue', null)
            ->assertJsonPath('data.duel.id', $id)
            ->assertJsonPath('data.duel.opponent.username', 'bo');

        $this->as($this->bo)->getJson('/api/duels/active')->assertJsonPath('data.duel.opponent.username', 'ada');
        $this->assertDatabaseCount('duel_queue_entries', 0);
    }

    public function test_the_question_is_hidden_during_the_countdown(): void
    {
        $id = $this->matched();

        $this->as($this->ada)->getJson("/api/duels/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'countdown')
            ->assertJsonPath('data.starts_in_ms', 5000)
            ->assertJsonPath('data.me.question', null)
            ->assertJsonPath('data.me.time_remaining_ms', 45000);

        $this->startClocks();

        $state = $this->as($this->ada)->getJson("/api/duels/{$id}")->assertJsonPath('data.status', 'active')->json('data');
        $this->assertNotNull($state['me']['question']);
        $this->assertArrayNotHasKey('is_correct', $state['me']['question']['options'][0]);
    }

    public function test_answers_are_refused_before_the_start(): void
    {
        $id = $this->matched();
        $question = $this->currentQuestion($this->ada, $id);
        $option = QuestionOption::where('question_id', $question)->first();

        $this->as($this->ada)->postJson("/api/duels/{$id}/answer", ['question_id' => $question, 'option_id' => $option->id])
            ->assertStatus(409)
            ->assertJsonPath('error', 'not_started');
    }

    public function test_both_players_get_the_same_questions_in_the_same_order(): void
    {
        $id = $this->matched();
        $ids = Duel::findOrFail($id)->question_ids;
        $this->assertCount(60, $ids);

        $this->startClocks();

        foreach ([0, 1, 2] as $i) {
            $this->assertSame($ids[$i], $this->currentQuestion($this->ada, $id));
            $this->assertSame($ids[$i], $this->currentQuestion($this->bo, $id));
            $this->travel(1)->seconds();
            $this->answer($this->ada, $id, true)->assertOk();
            $this->answer($this->bo, $id, false)->assertOk();
        }
    }

    public function test_the_next_question_of_the_shared_list_is_sent_ahead(): void
    {
        $id = $this->matched();
        $ids = Duel::findOrFail($id)->question_ids;
        $this->startClocks();

        $me = $this->as($this->ada)->getJson("/api/duels/{$id}")->json('data.me');
        $this->assertSame($ids[0], $me['question']['id']);
        $this->assertSame($ids[1], $me['next_question']['id']);

        $after = $this->answer($this->ada, $id, true)->assertOk()->json('data.duel.me');
        $this->assertSame($me['next_question'], $after['question']);
        $this->assertSame($ids[2], $after['next_question']['id']);
    }

    // ---- playing -------------------------------------------------------

    public function test_a_correct_answer_scores_and_banks_time_like_solo(): void
    {
        $id = $this->matched();
        $this->startClocks();

        $this->answer($this->ada, $id, true)
            ->assertOk()
            ->assertJsonPath('data.result.correct', true)
            ->assertJsonPath('data.result.points_awarded', 10)
            ->assertJsonPath('data.duel.me.score', 10)
            ->assertJsonPath('data.duel.me.time_remaining_ms', 47000);
    }

    public function test_you_can_see_your_opponents_progress_but_never_their_question(): void
    {
        $id = $this->matched();
        $this->startClocks();
        $this->answer($this->ada, $id, true)->assertOk();

        $state = $this->as($this->bo)->getJson("/api/duels/{$id}")->json('data');

        $this->assertSame(10, $state['opponent']['score']);
        $this->assertSame(1, $state['opponent']['correct_count']);
        $this->assertArrayNotHasKey('question', $state['opponent']);
        $this->assertSame(0, $state['me']['score']);
    }

    public function test_solo_endpoints_cannot_touch_a_duel_run(): void
    {
        $id = $this->matched();
        $sessionId = GameSession::where('user_id', $this->ada->id)->where('duel_id', $id)->value('id');

        $this->as($this->ada)->postJson("/api/sessions/{$sessionId}/finish")->assertNotFound();
        $this->as($this->ada)->getJson('/api/sessions/active')->assertOk()->assertJsonPath('data', null);
    }

    // ---- settling ------------------------------------------------------

    public function test_the_higher_score_wins_and_is_paid_once(): void
    {
        $id = $this->matched();
        $this->startClocks();
        $this->answer($this->ada, $id, true)->assertOk();

        $this->leave($this->ada, $id);
        $this->as($this->bo)->getJson("/api/duels/{$id}")->assertJsonPath('data.status', 'active'); // bo still playing
        $this->leave($this->bo, $id);

        $this->as($this->ada)->getJson("/api/duels/{$id}")
            ->assertJsonPath('data.status', 'finished')
            ->assertJsonPath('data.result.outcome', 'win')
            ->assertJsonPath('data.result.my_score', 10)
            ->assertJsonPath('data.result.rating_delta', 16)
            ->assertJsonPath('data.result.xp_awarded', 35)      // 10 score + 25 win bonus
            ->assertJsonPath('data.result.points_awarded', 6);  // 1 + 5 win bonus

        $this->as($this->bo)->getJson("/api/duels/{$id}")
            ->assertJsonPath('data.result.outcome', 'loss')
            ->assertJsonPath('data.result.rating_delta', -16)
            ->assertJsonPath('data.result.xp_awarded', 0);

        $ada = $this->ada->fresh();
        $this->assertSame(1016, $ada->duel_rating);
        $this->assertSame(35, $ada->xp);
        $this->assertSame(6, $ada->points);
        $this->assertSame(1, $ada->duels_won);
        $this->assertSame(984, $this->bo->fresh()->duel_rating);
        $this->assertSame(1, $this->bo->fresh()->duels_lost);

        // Reading the result again, or leaving again, must not pay twice.
        $this->as($this->ada)->getJson("/api/duels/{$id}")->assertOk();
        $this->leave($this->ada, $id);
        $this->assertSame(35, $this->ada->fresh()->xp);
        $this->assertSame(1016, $this->ada->fresh()->duel_rating);
    }

    public function test_equal_scores_are_a_draw_and_ratings_stay_put(): void
    {
        $id = $this->matched();
        $this->startClocks();
        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);

        $this->as($this->ada)->getJson("/api/duels/{$id}")
            ->assertJsonPath('data.result.outcome', 'draw')
            ->assertJsonPath('data.result.rating_delta', 0)
            ->assertJsonPath('data.result.xp_awarded', 0);

        $this->assertSame(1, $this->ada->fresh()->duels_drawn);
        $this->assertSame(1000, $this->bo->fresh()->duel_rating);
        $this->assertNull(Duel::findOrFail($id)->winner_user_id);
    }

    public function test_when_scores_tie_more_correct_answers_win(): void
    {
        // Same score is rare, so force it: both end on 10, but bo needs two answers to get there.
        $id = $this->matched();
        $this->startClocks();
        GameSession::where('user_id', $this->ada->id)->update(['score' => 20, 'correct_count' => 1]);
        GameSession::where('user_id', $this->bo->id)->update(['score' => 20, 'correct_count' => 2]);
        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);

        $this->as($this->bo)->getJson("/api/duels/{$id}")->assertJsonPath('data.result.outcome', 'win');
    }

    public function test_beating_a_higher_rated_player_earns_more(): void
    {
        $this->bo->forceFill(['duel_rating' => 1200])->save();

        // 200 apart is outside the starting window of 150, so they only meet once the window has widened.
        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'football'])->assertJsonPath('data.duel', null);
        $this->as($this->bo)->postJson('/api/duels/queue', ['category' => 'football'])->assertJsonPath('data.duel', null);

        $this->travel(5)->seconds(); // window is now 200
        $id = $this->as($this->ada)->getJson('/api/duels/active')->assertJsonPath('data.queue', null)->json('data.duel.id');
        $this->assertNotNull($id);

        $this->startClocks();
        $this->answer($this->ada, $id, true)->assertOk();
        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);

        // Expected score for the 1000 player is about 0.24, so a win is worth round(32 * 0.76) = 24.
        $this->assertSame(1024, $this->ada->fresh()->duel_rating);
        $this->assertSame(1176, $this->bo->fresh()->duel_rating);
    }

    public function test_a_duel_ends_by_itself_when_both_clocks_run_out(): void
    {
        $id = $this->matched();

        $this->travel(5 + 46)->seconds(); // countdown, then more than the 45 second bank

        $this->as($this->ada)->getJson("/api/duels/{$id}")
            ->assertJsonPath('data.status', 'finished')
            ->assertJsonPath('data.result.outcome', 'draw');
    }

    public function test_the_hard_deadline_ends_a_duel_even_with_time_banked(): void
    {
        config(['game.duel.max_duration_ms' => 10_000]);
        $id = $this->matched();
        $this->startClocks();

        $this->travel(11)->seconds();

        $this->as($this->bo)->getJson("/api/duels/{$id}")->assertJsonPath('data.status', 'finished');
    }

    // ---- queue housekeeping -------------------------------------------

    public function test_players_who_stop_polling_are_dropped_from_the_queue(): void
    {
        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'football'])->assertOk();
        $this->travel(9)->seconds();

        $this->as($this->bo)->postJson('/api/duels/queue', ['category' => 'football'])
            ->assertJsonPath('data.duel', null)
            ->assertJsonPath('data.queue.category', 'football');

        $this->assertDatabaseMissing('duel_queue_entries', ['user_id' => $this->ada->id]);
    }

    public function test_leaving_the_queue_removes_you(): void
    {
        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'football'])->assertOk();
        $this->as($this->ada)->deleteJson('/api/duels/queue')->assertOk();
        $this->as($this->ada)->getJson('/api/duels/active')->assertJsonPath('data.queue', null)->assertJsonPath('data.duel', null);

        $this->as($this->bo)->postJson('/api/duels/queue', ['category' => 'football'])->assertJsonPath('data.duel', null);
    }

    public function test_players_in_different_categories_are_not_matched(): void
    {
        app(QuestionImporter::class)->import(collect(range(1, 12))->map(fn ($i) => [
            'category' => 'crypto', 'difficulty' => 'easy', 'question' => "crypto q{$i}?",
            'correct' => 'Right', 'incorrect' => ['A', 'B', 'C'], 'explanation' => 'x',
        ])->all(), QuestionSource::Own);

        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'football'])->assertOk();
        $this->as($this->bo)->postJson('/api/duels/queue', ['category' => 'crypto'])->assertJsonPath('data.duel', null);
    }

    // ---- rules of entry ------------------------------------------------

    public function test_a_category_without_enough_questions_cannot_host_a_duel(): void
    {
        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'crypto'])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'not_enough_questions');
    }

    public function test_you_cannot_queue_or_start_solo_while_the_other_is_running(): void
    {
        $this->as($this->ada)->postJson('/api/sessions/start', ['category' => 'football'])->assertCreated();
        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'football'])
            ->assertStatus(409)->assertJsonPath('error', 'round_in_progress');

        $this->as($this->ada)->postJson('/api/sessions/1/finish')->assertSuccessful();
        $id = $this->matched();
        $this->assertNotNull($id);

        $this->as($this->ada)->postJson('/api/sessions/start', ['category' => 'football'])
            ->assertStatus(409)->assertJsonPath('error', 'duel_in_progress');
        $this->as($this->ada)->postJson('/api/duels/queue', ['category' => 'football'])
            ->assertStatus(409)->assertJsonPath('error', 'duel_in_progress');
    }

    public function test_someone_outside_the_duel_cannot_see_or_play_it(): void
    {
        $id = $this->matched();
        $stranger = User::factory()->create();

        $this->as($stranger)->getJson("/api/duels/{$id}")->assertNotFound();
        $this->as($stranger)->postJson("/api/duels/{$id}/answer", ['question_id' => 1, 'option_id' => 1])->assertNotFound();
        $this->as($stranger)->postJson("/api/duels/{$id}/leave")->assertNotFound();
    }
}
