<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\GameSession;
use App\Models\QuestionOption;
use App\Models\Tournament;
use App\Models\User;
use App\Services\QuestionImporter;
use Carbon\Carbon;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TournamentTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Africa/Lagos';

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Badge rewards have their own tests (AchievementTest); here they would blur the points assertions.
        config(['game.achievements' => []]);
        // These tests use plain users; the wallet gate has its own tests (WalletAuthTest).
        config(['game.require_wallet' => false]);

        config(['game.tournament.timezone' => self::TZ]);
        // Wednesday 4 November 2026, 10:00 in Lagos.
        $this->travelTo(Carbon::parse('2026-11-04 10:00:00', self::TZ));

        $this->seed(CategorySeeder::class);
        $this->bank(15, 20, 20);

        foreach (['ada', 'bo', 'cy', 'di'] as $name) {
            $this->u[$name] = User::factory()->create(['username' => $name]);
        }
    }

    // ---- helpers -------------------------------------------------------

    private function bank(int $easy, int $medium, int $hard): void
    {
        $rows = [];
        foreach (['easy' => $easy, 'medium' => $medium, 'hard' => $hard] as $difficulty => $count) {
            for ($i = 1; $i <= $count; $i++) {
                $rows[] = [
                    'category' => 'football', 'difficulty' => $difficulty,
                    'question' => "football {$difficulty} question {$i}?",
                    'correct' => 'Right', 'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'], 'explanation' => 'Because.',
                ];
            }
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);
    }

    private function as(string $name): static
    {
        Sanctum::actingAs($this->u[$name]);

        return $this;
    }

    private function daily(): Tournament
    {
        $this->as('ada')->getJson('/api/tournaments')->assertOk(); // opens them
        return Tournament::where('type', 'daily')->orderByDesc('id')->firstOrFail();
    }

    private function play(string $name, Tournament $t): TestResponse
    {
        return $this->as($name)->postJson("/api/tournaments/{$t->id}/play");
    }

    private function answer(string $name, int $sessionId, bool $correct = true): TestResponse
    {
        $question = (int) GameSession::whereKey($sessionId)->value('current_question_id');
        $option = QuestionOption::where('question_id', $question)->where('is_correct', $correct)->firstOrFail();

        return $this->as($name)->postJson("/api/sessions/{$sessionId}/answer", ['question_id' => $question, 'option_id' => $option->id]);
    }

    /** Plays one attempt: $right correct answers, then ends the round. Returns the session id. */
    private function attempt(string $name, Tournament $t, int $right): int
    {
        $id = (int) $this->play($name, $t)->assertCreated()->json('data.id');
        for ($i = 0; $i < $right; $i++) {
            $this->answer($name, $id)->assertOk();
        }
        $this->as($name)->postJson("/api/sessions/{$id}/finish")->assertSuccessful();

        return $id;
    }

    private function goToNextDay(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 00:00:10', self::TZ));
    }

    // ---- opening -------------------------------------------------------

    public function test_a_daily_weekly_and_monthly_tournament_are_open(): void
    {
        $open = collect($this->as('ada')->getJson('/api/tournaments')->assertOk()->json('data.open'))->keyBy('type');

        $this->assertSame(['daily', 'monthly', 'weekly'], $open->keys()->sort()->values()->all());

        // Daily ends at midnight Lagos time, weekly the next Monday, monthly on 1 December.
        $this->assertSame(14 * 3_600_000, $open['daily']['ends_in_ms']);
        $this->assertSame((4 * 24 + 14) * 3_600_000, $open['weekly']['ends_in_ms']);
        $this->assertSame((26 * 24 + 14) * 3_600_000, $open['monthly']['ends_in_ms']);

        $this->assertSame('football', $open['daily']['category']['slug']);
        $this->assertSame(3, $open['daily']['max_attempts']);
        $this->assertSame(500, $open['daily']['prize_pool']);
        $this->assertSame([150, 100, 60], $open['daily']['prizes']);
        $this->assertNull($open['daily']['me']);
    }

    public function test_opening_is_idempotent(): void
    {
        $this->as('ada')->getJson('/api/tournaments');
        $this->as('bo')->getJson('/api/tournaments');
        $this->as('ada')->getJson('/api/tournaments');

        $this->assertSame(3, Tournament::count());
    }

    public function test_a_category_without_enough_questions_gets_no_tournament(): void
    {
        \App\Models\Question::query()->update(['status' => 'retired']);

        $this->as('ada')->getJson('/api/tournaments')->assertOk()->assertJsonCount(0, 'data.open');
    }

    public function test_a_category_with_only_one_difficulty_still_gets_a_tournament(): void
    {
        \App\Models\Question::query()->update(['status' => 'retired']);

        $rows = [];
        for ($i = 1; $i <= 25; $i++) {
            $rows[] = ['category' => 'football', 'difficulty' => 'easy', 'question' => "only easy {$i}?",
                'correct' => 'Right', 'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'], 'explanation' => 'x'];
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);

        $this->as('ada')->getJson('/api/tournaments')->assertOk()->assertJsonCount(3, 'data.open');
        $this->assertCount(25, Tournament::where('type', 'daily')->firstOrFail()->question_ids);
    }

    // ---- playing -------------------------------------------------------

    public function test_everyone_gets_the_same_questions_in_the_same_order(): void
    {
        $t = $this->daily();
        $this->assertCount(55, $t->question_ids);

        $a = (int) $this->play('ada', $t)->assertCreated()->json('data.id');
        $b = (int) $this->play('bo', $t)->assertCreated()->json('data.id');

        $current = fn (int $id) => (int) GameSession::whereKey($id)->value('current_question_id');

        foreach ([0, 1, 2] as $i) {
            $this->assertSame($t->question_ids[$i], $current($a));
            $this->assertSame($t->question_ids[$i], $current($b));
            $this->answer('ada', $a)->assertOk();
            $this->answer('bo', $b, false)->assertOk();
        }
    }

    public function test_the_next_question_sent_ahead_is_the_next_on_the_list(): void
    {
        $t = $this->daily();
        $state = $this->play('ada', $t)->assertCreated()->json('data');

        $this->assertSame($t->question_ids[0], $state['question']['id']);
        $this->assertSame($t->question_ids[1], $state['next_question']['id']);

        $after = $this->answer('ada', $state['id'])->assertOk()->json('data.session');
        // Shown exactly as it was sent ahead: same options in the same order.
        $this->assertSame($state['next_question'], $after['question']);
        $this->assertSame($t->question_ids[2], $after['next_question']['id']);
    }

    public function test_the_round_is_cut_off_when_the_tournament_ends(): void
    {
        $t = $this->daily();
        $id = (int) $this->play('ada', $t)->json('data.id');

        $this->assertSame((int) round($t->ends_at->getPreciseTimestamp(3)), (int) GameSession::whereKey($id)->value('deadline_ms'));

        $this->goToNextDay();

        $this->as('ada')->getJson('/api/sessions/active')->assertOk()->assertJsonPath('data.status', 'finished');
    }

    public function test_attempts_are_limited(): void
    {
        $t = $this->daily();
        $t->update(['max_attempts' => 2]);

        $this->attempt('ada', $t, 1);
        $this->as('ada')->getJson("/api/tournaments/{$t->id}")->assertJsonPath('data.me.attempts_left', 1);
        $this->attempt('ada', $t, 1);

        $this->play('ada', $t)->assertStatus(409)->assertJsonPath('error', 'no_attempts_left');
        $this->as('ada')->getJson("/api/tournaments/{$t->id}")->assertJsonPath('data.me.attempts_left', 0);

        // Another player still has theirs.
        $this->play('bo', $t)->assertCreated();
    }

    public function test_an_attempt_earns_xp_but_no_points(): void
    {
        $t = $this->daily();
        $this->attempt('ada', $t, 3); // 30 points of score

        $ada = $this->u['ada']->fresh();
        $this->assertSame(30, $ada->xp);
        $this->assertSame(0, $ada->points);
    }

    public function test_you_cannot_start_an_attempt_while_another_round_is_running(): void
    {
        $t = $this->daily();
        $this->as('ada')->postJson('/api/sessions/start', ['category' => 'football'])->assertCreated();

        $this->play('ada', $t)->assertStatus(409)->assertJsonPath('error', 'round_in_progress');
    }

    // ---- ranking -------------------------------------------------------

    public function test_the_best_attempt_counts_and_a_worse_one_does_not_replace_it(): void
    {
        $t = $this->daily();
        $this->attempt('ada', $t, 3);   // 30
        $this->attempt('ada', $t, 1);   // 10: worse

        $this->as('ada')->getJson("/api/tournaments/{$t->id}")
            ->assertJsonPath('data.me.best_score', 30)
            ->assertJsonPath('data.me.rank', 1)
            ->assertJsonPath('data.leaderboard.0.best_score', 30);

        $this->attempt('ada', $t, 4);   // 50: better
        $this->as('ada')->getJson("/api/tournaments/{$t->id}")->assertJsonPath('data.me.best_score', 50);
    }

    public function test_the_leaderboard_is_ordered_and_ties_go_to_whoever_got_there_first(): void
    {
        $t = $this->daily();

        $this->attempt('bo', $t, 2);    // 20, first to get it
        $this->travel(5)->seconds();
        $this->attempt('ada', $t, 2);   // 20, later
        $this->attempt('cy', $t, 4);    // 50

        $board = $this->as('di')->getJson("/api/tournaments/{$t->id}")->json('data.leaderboard');

        $this->assertSame(['cy', 'bo', 'ada'], array_column($board, 'username'));
        $this->assertSame([1, 2, 3], array_column($board, 'rank'));
        $this->as('ada')->getJson("/api/tournaments/{$t->id}")->assertJsonPath('data.me.rank', 3);
    }

    public function test_a_zero_score_does_not_make_the_board(): void
    {
        $t = $this->daily();
        $this->attempt('ada', $t, 0);
        $this->attempt('bo', $t, 1);

        $this->as('cy')->getJson("/api/tournaments/{$t->id}")
            ->assertJsonCount(1, 'data.leaderboard')
            ->assertJsonPath('data.entrants', 1);
    }

    // ---- closing and prizes -------------------------------------------

    public function test_prizes_are_split_by_rank_and_paid_once(): void
    {
        $t = $this->daily();
        $this->attempt('ada', $t, 4); // 50
        $this->attempt('bo', $t, 3);  // 30
        $this->attempt('cy', $t, 2);  // 20
        $this->attempt('di', $t, 1);  // 10

        $this->goToNextDay();
        $this->as('ada')->getJson('/api/tournaments')->assertOk();

        // 500 points over four places, shares 30/20/12/8 scaled to the whole pool; the remainder goes to 1st.
        $this->assertSame(216, $this->u['ada']->fresh()->points);
        $this->assertSame(142, $this->u['bo']->fresh()->points);
        $this->assertSame(85, $this->u['cy']->fresh()->points);
        $this->assertSame(57, $this->u['di']->fresh()->points);
        $this->assertNotNull($t->fresh()->settled_at);

        // Asking again changes nothing.
        $this->as('bo')->getJson('/api/tournaments');
        $this->as('bo')->getJson("/api/tournaments/{$t->id}");
        $this->assertSame(216, $this->u['ada']->fresh()->points);

        $closed = collect($this->as('bo')->getJson('/api/tournaments')->json('data.closed'))->firstWhere('type', 'daily');
        $this->assertSame('closed', $closed['status']);
        $this->assertSame(2, $closed['me']['rank']);
        $this->assertSame(142, $closed['me']['prize_points']);

        // The next day's tournament has already opened.
        $this->assertSame(2, Tournament::where('type', 'daily')->count());
    }

    public function test_the_prize_split_always_adds_up_to_the_pool(): void
    {
        $service = app(\App\Services\TournamentService::class);

        foreach ([3, 4, 7, 10, 25] as $placed) {
            foreach ([500, 3000, 10000, 777] as $pool) {
                $prizes = $service->prizes($pool, $placed);
                $this->assertSame($pool, array_sum($prizes), "pool {$pool}, {$placed} placed");
                $this->assertSame($prizes, collect($prizes)->sortDesc()->values()->all(), 'higher rank never earns less');
            }
        }
    }

    public function test_no_prizes_when_too_few_players_scored(): void
    {
        $t = $this->daily();
        $this->attempt('ada', $t, 3);
        $this->attempt('bo', $t, 2);

        $this->goToNextDay();
        $this->as('ada')->getJson('/api/tournaments');

        $this->assertSame(0, $this->u['ada']->fresh()->points);
        $this->as('ada')->getJson("/api/tournaments/{$t->id}")
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.me.rank', 1)
            ->assertJsonPath('data.me.prize_points', 0);
    }

    public function test_a_round_still_running_at_the_end_is_counted(): void
    {
        $t = $this->daily();
        $this->attempt('bo', $t, 2);
        $this->attempt('cy', $t, 1);
        $this->attempt('di', $t, 1);

        $id = (int) $this->play('ada', $t)->json('data.id');
        $this->answer('ada', $id)->assertOk();
        $this->answer('ada', $id)->assertOk();
        $this->answer('ada', $id)->assertOk(); // 30, round left open

        $this->goToNextDay();
        $this->as('di')->getJson('/api/tournaments');

        $this->as('di')->getJson("/api/tournaments/{$t->id}")->assertJsonPath('data.leaderboard.0.username', 'ada');
    }

    public function test_an_ended_tournament_cannot_be_played(): void
    {
        $t = $this->daily();
        $this->goToNextDay();

        $this->play('ada', $t)->assertStatus(409)->assertJsonPath('error', 'tournament_not_open');
    }

    public function test_tick_command_opens_and_settles(): void
    {
        $this->artisan('tournaments:tick')->assertSuccessful();
        $this->assertSame(3, Tournament::count());
    }
}
