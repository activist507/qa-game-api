<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\Category;
use App\Models\DailyQuest;
use App\Models\GameSession;
use App\Models\QuestionOption;
use App\Models\User;
use App\Models\UserAchievement;
use App\Services\AchievementService;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AchievementTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        // A small, known set so the tests do not depend on the real targets and rewards.
        config(['game.achievements' => [
            'first_round' => ['title' => 'First steps', 'description' => 'Finish a round.', 'metric' => 'rounds', 'target' => 1, 'reward' => 5, 'icon' => 'play'],
            'rounds_3' => ['title' => 'Three', 'description' => 'Finish 3 rounds.', 'metric' => 'rounds', 'target' => 3, 'reward' => 7, 'icon' => 'play'],
            'correct_6' => ['title' => 'Six right', 'description' => 'Six right answers.', 'metric' => 'correct', 'target' => 6, 'reward' => 11, 'icon' => 'target'],
            'score_50' => ['title' => 'Fifty', 'description' => 'Score 50.', 'metric' => 'best_score', 'target' => 50, 'reward' => 13, 'icon' => 'zap'],
            'combo_4' => ['title' => 'Four in a row', 'description' => 'Combo 4.', 'metric' => 'best_combo', 'target' => 4, 'reward' => 17, 'icon' => 'flame'],
            'level_3' => ['title' => 'Level three', 'description' => 'Reach level 3.', 'metric' => 'level', 'target' => 3, 'reward' => 19, 'icon' => 'trending-up'],
            'streak_2' => ['title' => 'Two days', 'description' => 'Two days.', 'metric' => 'streak', 'target' => 2, 'reward' => 23, 'icon' => 'calendar'],
            'duel_1' => ['title' => 'First blood', 'description' => 'Win a duel.', 'metric' => 'duels_won', 'target' => 1, 'reward' => 29, 'icon' => 'swords'],
            'quests_2' => ['title' => 'Two quests', 'description' => 'Claim 2.', 'metric' => 'quests', 'target' => 2, 'reward' => 31, 'icon' => 'check'],
        ]]);

        $this->seed(CategorySeeder::class);
        $this->ada = User::factory()->create(['username' => 'ada']);
        Sanctum::actingAs($this->ada);
    }

    private function service(): AchievementService
    {
        return app(AchievementService::class);
    }

    private function finished(User $user, int $right, int $wrong = 0, int $score = 10, int $combo = 1, array $extra = []): GameSession
    {
        return GameSession::create($extra + [
            'user_id' => $user->id,
            'category_id' => Category::where('slug', 'football')->value('id'),
            'status' => 'finished',
            'time_bank_ms' => 0,
            'score' => $score,
            'correct_count' => $right,
            'wrong_count' => $wrong,
            'best_streak' => $combo,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }

    private function unlockedKeys(User $user): array
    {
        return UserAchievement::where('user_id', $user->id)->orderBy('key')->pluck('key')->all();
    }

    // ---- unlocking ------------------------------------------------------

    public function test_nothing_unlocks_for_a_brand_new_player(): void
    {
        $this->assertSame([], $this->service()->evaluate($this->ada));
        $this->assertSame([], $this->unlockedKeys($this->ada));
    }

    public function test_a_finished_round_unlocks_a_badge_and_pays_its_reward_once(): void
    {
        $this->finished($this->ada, right: 3);
        $before = $this->ada->points;

        $this->assertSame(['first_round'], $this->service()->evaluate($this->ada));
        $this->assertSame($before + 5, $this->ada->points);

        // Evaluating again changes nothing: no second unlock and no second payment.
        $this->assertSame([], $this->service()->evaluate($this->ada));
        $this->assertSame($before + 5, $this->ada->points);
        $this->assertSame(['first_round'], $this->unlockedKeys($this->ada));
    }

    public function test_one_evaluation_can_unlock_several_badges(): void
    {
        $this->finished($this->ada, right: 6, wrong: 0, score: 80, combo: 5);

        $keys = $this->service()->evaluate($this->ada);
        sort($keys);

        $this->assertSame(['combo_4', 'correct_6', 'first_round', 'score_50'], $keys);
        $this->assertSame(5 + 11 + 13 + 17, $this->ada->points);
    }

    public function test_rounds_with_too_few_answers_do_not_count_as_rounds(): void
    {
        config(['game.quests.min_answers' => 3]);
        $this->finished($this->ada, right: 1, wrong: 1);

        $this->assertSame([], $this->service()->evaluate($this->ada));
    }

    public function test_unfinished_rounds_do_not_count(): void
    {
        $this->finished($this->ada, right: 9, score: 999, combo: 9, extra: ['status' => 'active', 'finished_at' => null]);

        $this->assertSame([], $this->service()->evaluate($this->ada));
    }

    public function test_other_players_rounds_do_not_count(): void
    {
        $bo = User::factory()->create(['username' => 'bo']);
        $this->finished($bo, right: 9, score: 999, combo: 9);

        $this->assertSame([], $this->service()->evaluate($this->ada));
    }

    public function test_level_streak_and_duel_wins_come_from_the_player(): void
    {
        $this->ada->forceFill(['level' => 3, 'best_streak_days' => 2, 'duels_won' => 1])->save();

        $keys = $this->service()->evaluate($this->ada);
        sort($keys);

        $this->assertSame(['duel_1', 'level_3', 'streak_2'], $keys);
        $this->assertSame(19 + 23 + 29, $this->ada->points);
    }

    public function test_a_tournament_round_counts_as_a_round_and_a_tournament_badge(): void
    {
        config(['game.achievements.tournament_1' => ['title' => 'Contender', 'description' => 'Play one.', 'metric' => 'tournaments', 'target' => 1, 'reward' => 3, 'icon' => 'trophy']]);

        $this->finished($this->ada, right: 3);
        $this->assertSame(['first_round'], $this->service()->evaluate($this->ada));

        $tournament = \App\Models\Tournament::create([
            'type' => 'daily', 'name' => 'Daily', 'category_id' => Category::where('slug', 'football')->value('id'),
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'question_ids' => [], 'max_attempts' => 3, 'prize_pool' => 100,
        ]);
        $this->finished($this->ada, right: 3, extra: ['tournament_id' => $tournament->id]);

        // The second round also brings the right-answer total to 6, which is its own badge here.
        $keys = $this->service()->evaluate($this->ada);
        sort($keys);
        $this->assertSame(['correct_6', 'tournament_1'], $keys);
    }

    public function test_claimed_quests_are_counted_but_unclaimed_ones_are_not(): void
    {
        foreach ([1, 2, 3] as $slot) {
            DailyQuest::create([
                'user_id' => $this->ada->id, 'quest_date' => '2026-11-04', 'slot' => $slot, 'type' => 'answers',
                'target' => 3, 'reward_points' => 1, 'progress' => 3, 'completed_at' => now(),
                'claimed_at' => $slot <= 1 ? now() : null,
            ]);
        }
        $this->assertSame([], $this->service()->evaluate($this->ada));

        DailyQuest::where('user_id', $this->ada->id)->where('slot', 2)->update(['claimed_at' => now()]);
        $this->assertSame(['quests_2'], $this->service()->evaluate($this->ada));
    }

    // ---- hooks: the badge arrives with the real action -------------------

    public function test_ending_a_real_round_unlocks_first_steps_and_saves_the_reward(): void
    {
        $rows = [];
        for ($i = 1; $i <= 40; $i++) {
            $d = $i <= 15 ? 'easy' : ($i <= 30 ? 'medium' : 'hard');
            $rows[] = ['category' => 'football', 'difficulty' => $d, 'question' => "q {$i}?", 'correct' => 'Right', 'incorrect' => ['A', 'B', 'C'], 'explanation' => 'x'];
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);

        $id = (int) $this->postJson('/api/sessions/start', ['category' => 'football'])->assertCreated()->json('data.id');
        for ($i = 0; $i < 3; $i++) {
            $q = (int) GameSession::whereKey($id)->value('current_question_id');
            $opt = QuestionOption::where('question_id', $q)->where('is_correct', true)->firstOrFail();
            $this->postJson("/api/sessions/{$id}/answer", ['question_id' => $q, 'option_id' => $opt->id])->assertOk();
        }
        $this->postJson("/api/sessions/{$id}/finish")->assertSuccessful();

        $this->assertContains('first_round', $this->unlockedKeys($this->ada));
        $fresh = $this->ada->fresh();
        $this->assertGreaterThanOrEqual(5, (int) $fresh->points); // round points plus the badge
        $this->assertSame(1, UserAchievement::where('user_id', $this->ada->id)->where('key', 'first_round')->count());
    }

    // ---- endpoints -------------------------------------------------------

    public function test_the_overview_lists_every_badge_with_progress(): void
    {
        $this->finished($this->ada, right: 3, wrong: 0, score: 20);
        $this->service()->evaluate($this->ada);

        $data = $this->getJson('/api/achievements')->assertOk()->json('data');

        $this->assertSame(9, $data['total']);
        $this->assertSame(1, $data['unlocked']);
        $this->assertCount(9, $data['items']);

        $items = collect($data['items'])->keyBy('key');
        $this->assertTrue($items['first_round']['unlocked']);
        $this->assertTrue($items['first_round']['is_new']);
        $this->assertNotNull($items['first_round']['unlocked_at']);

        $this->assertFalse($items['rounds_3']['unlocked']);
        $this->assertSame(1, $items['rounds_3']['progress']);
        $this->assertSame(3, $items['rounds_3']['target']);
        $this->assertSame(3, $items['correct_6']['progress']);
        $this->assertSame(20, $items['score_50']['progress']);
        $this->assertNull($items['rounds_3']['unlocked_at']);
    }

    public function test_progress_never_exceeds_the_target(): void
    {
        $this->finished($this->ada, right: 30, score: 900, combo: 30);

        $items = collect($this->getJson('/api/achievements')->json('data.items'))->keyBy('key');

        $this->assertSame(6, $items['correct_6']['progress']);
        $this->assertSame(50, $items['score_50']['progress']);
    }

    public function test_marking_badges_as_seen_clears_the_new_flag(): void
    {
        $this->finished($this->ada, right: 3);
        $this->service()->evaluate($this->ada);

        $this->postJson('/api/achievements/seen')->assertOk();

        $items = collect($this->getJson('/api/achievements')->json('data.items'))->keyBy('key');
        $this->assertTrue($items['first_round']['unlocked']);
        $this->assertFalse($items['first_round']['is_new']);
    }

    public function test_a_public_profile_lists_badges_but_not_when_or_how_much_they_paid(): void
    {
        $this->finished($this->ada, right: 3);
        $this->service()->evaluate($this->ada);

        $data = $this->getJson('/api/players/ada')->assertOk()->json('data.badges');

        $this->assertSame(1, $data['unlocked']);
        $this->assertSame(9, $data['total']);
        $this->assertSame([['key' => 'first_round', 'title' => 'First steps', 'icon' => 'play']], $data['items']);
    }

    public function test_a_keys_removed_from_config_do_not_break_profiles_or_the_overview(): void
    {
        UserAchievement::create(['user_id' => $this->ada->id, 'key' => 'retired_badge', 'unlocked_at' => now()]);

        $this->getJson('/api/achievements')->assertOk();
        $this->assertSame(0, $this->getJson('/api/players/ada')->json('data.badges.unlocked'));
    }
}
