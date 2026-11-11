<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\DailyQuest;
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

class QuestTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Africa/Lagos';

    private User $ada;
    private User $bo;

    protected function setUp(): void
    {
        parent::setUp();

        // Badge rewards have their own tests (AchievementTest); here they would blur the points assertions.
        config(['game.achievements' => []]);
        config(['game.require_wallet' => false]); // wallet gate: see WalletAuthTest

        config(['game.quests.timezone' => self::TZ, 'game.tournament.timezone' => self::TZ]);
        $this->at('2026-11-04 10:00:00'); // a Wednesday

        $this->seed(CategorySeeder::class);
        $this->bank(15, 20, 20);

        $this->ada = User::factory()->create(['username' => 'ada']);
        $this->bo = User::factory()->create(['username' => 'bo']);
        Sanctum::actingAs($this->ada);
    }

    // ---- helpers -------------------------------------------------------

    private function at(string $lagosTime): void
    {
        $this->travelTo(Carbon::parse($lagosTime, self::TZ));
    }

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

    private function answer(int $sessionId, bool $correct = true): TestResponse
    {
        $question = (int) GameSession::whereKey($sessionId)->value('current_question_id');
        $option = QuestionOption::where('question_id', $question)->where('is_correct', $correct)->firstOrFail();

        return $this->postJson("/api/sessions/{$sessionId}/answer", ['question_id' => $question, 'option_id' => $option->id]);
    }

    /** A solo round with $right correct and $wrong wrong answers, then ends it. */
    private function round(int $right, int $wrong = 0): int
    {
        $id = (int) $this->postJson('/api/sessions/start', ['category' => 'football'])->assertCreated()->json('data.id');
        for ($i = 0; $i < $right; $i++) {
            $this->answer($id)->assertOk();
        }
        for ($i = 0; $i < $wrong; $i++) {
            $this->answer($id, false)->assertOk();
        }
        $this->postJson("/api/sessions/{$id}/finish")->assertSuccessful();

        return $id;
    }

    /** Three easy quests that a 3-answer round completes, so tests can be short. */
    private function easyPool(): void
    {
        config(['game.quests.pool' => [
            'answers' => ['metric' => 'answers', 'target' => 3, 'reward' => 10, 'title' => 'Answer {target} questions'],
            'correct' => ['metric' => 'correct', 'target' => 3, 'reward' => 15, 'title' => 'Get {target} right'],
            'rounds' => ['metric' => 'rounds', 'target' => 1, 'reward' => 20, 'title' => 'Finish {target} round'],
        ]]);
    }

    private function overview(): array
    {
        // actingAs keeps the model it was given, and rounds change the user in the database,
        // so reload before asking (the real app loads the user fresh on every request).
        $current = $this->app['auth']->guard('sanctum')->user();
        if ($current) {
            Sanctum::actingAs($current->fresh());
        }

        return $this->getJson('/api/quests')->assertOk()->json('data');
    }

    // ---- the daily set -------------------------------------------------

    public function test_a_player_gets_three_different_quests_and_the_same_ones_all_day(): void
    {
        $first = $this->overview();
        $this->assertCount(3, $first['quests']);
        $this->assertCount(3, array_unique(array_column($first['quests'], 'type')));
        $this->assertSame(14 * 3_600_000, $first['resets_in_ms']); // midnight Lagos is 14 hours away

        $this->travel(5)->hours();
        $this->assertSame(array_column($first['quests'], 'id'), array_column($this->overview()['quests'], 'id'));
        $this->assertSame(3, DailyQuest::where('user_id', $this->ada->id)->count());
    }

    public function test_the_set_changes_the_next_day_and_unfinished_quests_do_not_carry_over(): void
    {
        $today = $this->overview();

        $this->at('2026-11-05 09:00:00');
        $tomorrow = $this->overview();

        $this->assertNotSame(array_column($today['quests'], 'id'), array_column($tomorrow['quests'], 'id'));
        $this->assertSame('2026-11-05', $tomorrow['date']);
        $this->assertSame([0, 0, 0], array_column($tomorrow['quests'], 'progress'));
    }

    public function test_quests_are_listed_with_readable_titles(): void
    {
        $titles = array_column($this->overview()['quests'], 'title');

        foreach ($titles as $title) {
            $this->assertStringNotContainsString('{target}', $title);
        }
    }

    // ---- progress ------------------------------------------------------

    public function test_a_finished_round_moves_the_matching_quests(): void
    {
        $this->easyPool();
        $this->round(right: 3);

        $quests = collect($this->overview()['quests'])->keyBy('type');
        $this->assertSame(3, $quests['answers']['progress']);
        $this->assertTrue($quests['answers']['completed']);
        $this->assertTrue($quests['correct']['completed']);
        $this->assertTrue($quests['rounds']['completed']);
        $this->assertFalse($quests['rounds']['claimed']);
    }

    public function test_wrong_answers_count_as_answers_but_not_as_right_ones(): void
    {
        $this->easyPool();
        $this->round(right: 1, wrong: 2);

        $quests = collect($this->overview()['quests'])->keyBy('type');
        $this->assertTrue($quests['answers']['completed']);
        $this->assertSame(1, $quests['correct']['progress']);
        $this->assertFalse($quests['correct']['completed']);
    }

    public function test_progress_adds_up_over_several_rounds(): void
    {
        config(['game.quests.pool' => ['answers' => ['metric' => 'answers', 'target' => 8, 'reward' => 10, 'title' => 'Answer {target}']]]);

        $this->round(right: 3);
        $this->assertSame(3, $this->overview()['quests'][0]['progress']);
        $this->round(right: 3);
        $this->assertFalse($this->overview()['quests'][0]['completed']);
        $this->round(right: 3);

        $quest = $this->overview()['quests'][0];
        $this->assertSame(8, $quest['progress']); // shown capped at the target
        $this->assertTrue($quest['completed']);
    }

    public function test_combo_and_score_quests_keep_the_best_not_the_total(): void
    {
        config(['game.quests.pool' => [
            'combo' => ['metric' => 'combo', 'target' => 5, 'reward' => 20, 'title' => '{target} in a row'],
            'score' => ['metric' => 'score', 'target' => 1000, 'reward' => 25, 'title' => 'Score {target}'],
        ]]);

        $this->round(right: 3);
        $this->round(right: 4);
        $this->round(right: 3);

        $quests = collect($this->overview()['quests'])->keyBy('type');
        $this->assertSame(4, $quests['combo']['progress']);
        $this->assertFalse($quests['combo']['completed']); // 3 + 4 + 3 would wrongly be 10
    }

    public function test_a_round_with_too_few_answers_counts_for_nothing(): void
    {
        $this->easyPool();
        $this->round(right: 2); // the minimum is 3

        $quests = $this->overview();
        $this->assertSame([0, 0, 0], array_column($quests['quests'], 'progress'));
        $this->assertSame(0, $quests['streak']['days']);
    }

    public function test_tournament_attempts_count_towards_a_tournament_quest(): void
    {
        config(['game.quests.pool' => ['tournament' => ['metric' => 'tournaments', 'target' => 1, 'reward' => 15, 'title' => 'Play a tournament attempt']]]);

        $this->getJson('/api/tournaments')->assertOk();
        $tournament = Tournament::where('type', 'daily')->firstOrFail();

        $id = (int) $this->postJson("/api/tournaments/{$tournament->id}/play")->assertCreated()->json('data.id');
        $this->answer($id)->assertOk();
        $this->answer($id)->assertOk();
        $this->answer($id)->assertOk();
        $this->postJson("/api/sessions/{$id}/finish")->assertSuccessful();

        $this->assertTrue($this->overview()['quests'][0]['completed']);
    }

    public function test_playing_a_duel_counts_for_both_players(): void
    {
        config(['game.quests.pool' => ['duel' => ['metric' => 'duels', 'target' => 1, 'reward' => 25, 'title' => 'Play a 1v1 duel']]]);

        $this->postJson('/api/duels/queue', ['category' => 'football'])->assertOk();
        Sanctum::actingAs($this->bo);
        $duelId = (int) $this->postJson('/api/duels/queue', ['category' => 'football'])->assertOk()->json('data.duel.id');
        $this->travel(5)->seconds(); // the countdown

        foreach ([$this->ada, $this->bo] as $player) {
            Sanctum::actingAs($player);
            for ($i = 0; $i < 3; $i++) {
                $question = (int) GameSession::where('user_id', $player->id)->where('duel_id', $duelId)->value('current_question_id');
                $option = QuestionOption::where('question_id', $question)->where('is_correct', true)->firstOrFail();
                $this->postJson("/api/duels/{$duelId}/answer", ['question_id' => $question, 'option_id' => $option->id])->assertOk();
            }
            $this->postJson("/api/duels/{$duelId}/leave")->assertOk();
        }

        foreach ([$this->ada, $this->bo] as $player) {
            Sanctum::actingAs($player);
            $this->assertTrue($this->overview()['quests'][0]['completed'], "{$player->username} should have progress");
            $this->assertSame(1, $this->overview()['streak']['days']);
        }
    }

    // ---- claiming ------------------------------------------------------

    public function test_claiming_pays_the_reward_once(): void
    {
        $this->easyPool();
        $this->round(right: 3);
        $before = $this->ada->fresh()->points; // the round itself paid some
        $quest = collect($this->overview()['quests'])->firstWhere('type', 'correct');

        $this->postJson("/api/quests/{$quest['id']}/claim")
            ->assertOk()
            ->assertJsonPath('data.reward_points', 15)
            ->assertJsonPath('data.bonus_points', 0);

        $this->assertSame($before + 15, $this->ada->fresh()->points);

        $this->postJson("/api/quests/{$quest['id']}/claim")->assertStatus(409)->assertJsonPath('error', 'already_claimed');
        $this->assertSame($before + 15, $this->ada->fresh()->points);
    }

    public function test_claiming_every_quest_adds_the_completion_bonus(): void
    {
        $this->easyPool();
        $this->round(right: 3);
        $before = $this->ada->fresh()->points;

        $paid = [];
        foreach ($this->overview()['quests'] as $quest) {
            $paid[] = $this->postJson("/api/quests/{$quest['id']}/claim")->assertOk()->json('data');
        }

        $this->assertSame([0, 0, 25], array_column($paid, 'bonus_points')); // only the last claim triggers it
        $this->assertSame($before + 10 + 15 + 20 + 25, $this->ada->fresh()->points);
    }

    public function test_an_unfinished_quest_cannot_be_claimed(): void
    {
        $quest = $this->overview()['quests'][0];

        $this->postJson("/api/quests/{$quest['id']}/claim")->assertStatus(409)->assertJsonPath('error', 'quest_not_complete');
    }

    public function test_yesterdays_quest_can_no_longer_be_claimed(): void
    {
        $this->easyPool();
        $this->round(right: 3);
        $quest = $this->overview()['quests'][0];

        $this->at('2026-11-05 00:30:00');

        $this->postJson("/api/quests/{$quest['id']}/claim")->assertStatus(409)->assertJsonPath('error', 'quest_expired');
    }

    public function test_you_cannot_claim_someone_elses_quest(): void
    {
        $this->easyPool();
        $this->round(right: 3);
        $quest = $this->overview()['quests'][0];

        Sanctum::actingAs($this->bo);
        $this->postJson("/api/quests/{$quest['id']}/claim")->assertNotFound();
    }

    // ---- streak --------------------------------------------------------

    public function test_the_streak_grows_once_per_day_and_pays_milestones(): void
    {
        $this->easyPool();

        $this->round(right: 3);
        $this->round(right: 3); // a second round the same day does not extend it
        $this->assertSame(1, $this->overview()['streak']['days']);

        $this->at('2026-11-05 11:00:00');
        $this->round(right: 3);
        $this->assertSame(2, $this->overview()['streak']['days']);

        $pointsBefore = $this->ada->fresh()->points;
        $this->at('2026-11-06 11:00:00');
        $this->round(right: 3);

        $streak = $this->overview()['streak'];
        $this->assertSame(3, $streak['days']);
        $this->assertSame(3, $streak['best']);
        $this->assertSame(['days' => 7, 'bonus' => 50], $streak['next_milestone']);

        // The round's own points (3 right answers = 30 score = 3 points) plus the day-3 bonus of 15.
        $this->assertSame($pointsBefore + 3 + 15, $this->ada->fresh()->points);
    }

    public function test_missing_a_day_resets_the_streak_but_keeps_the_best(): void
    {
        $this->round(right: 3);
        $this->at('2026-11-05 11:00:00');
        $this->round(right: 3);

        $this->at('2026-11-08 11:00:00'); // skipped the 6th and 7th
        $this->assertSame(0, $this->overview()['streak']['days']);

        $this->round(right: 3);
        $streak = $this->overview()['streak'];
        $this->assertSame(1, $streak['days']);
        $this->assertSame(2, $streak['best']);
    }

    public function test_the_streak_is_at_risk_until_you_play_today(): void
    {
        $this->round(right: 3);
        $this->at('2026-11-05 11:00:00');

        $streak = $this->overview()['streak'];
        $this->assertSame(1, $streak['days']);
        $this->assertTrue($streak['at_risk']);
        $this->assertFalse($streak['active_today']);

        $this->round(right: 3);
        $this->assertFalse($this->overview()['streak']['at_risk']);
        $this->assertTrue($this->overview()['streak']['active_today']);
    }

    public function test_milestone_bonuses_repeat_after_the_last_one(): void
    {
        $quests = app(\App\Services\QuestService::class);

        $this->assertSame(15, $quests->milestoneBonus(3));
        $this->assertSame(300, $quests->milestoneBonus(30));
        $this->assertSame(0, $quests->milestoneBonus(31));
        $this->assertSame(0, $quests->milestoneBonus(45));
        $this->assertSame(300, $quests->milestoneBonus(60));
        $this->assertSame(0, $quests->milestoneBonus(8));
    }

    public function test_the_day_is_the_games_time_zone_not_utc(): void
    {
        // 00:30 in Lagos on the 5th is still 23:30 on the 4th in UTC. The day must follow Lagos, not UTC.
        $this->at('2026-11-04 23:30:00');
        $a = $this->overview();
        $this->at('2026-11-05 00:30:00');
        $b = $this->overview();

        $this->assertSame('2026-11-04', $a['date']);
        $this->assertSame('2026-11-05', $b['date']);
    }
}
