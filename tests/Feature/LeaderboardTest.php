<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\GameSession;
use App\Models\User;
use App\Services\LeaderboardService;
use Carbon\Carbon;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaderboardTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        config(['game.quests.timezone' => 'Africa/Lagos']);
        Carbon::setTestNow(Carbon::parse('2026-11-04 10:00:00', 'Africa/Lagos')); // a Wednesday

        $this->seed(CategorySeeder::class);
        $this->ada = User::factory()->create(['username' => 'ada', 'xp' => 500, 'level' => 5]);
        Sanctum::actingAs($this->ada);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function round(User $user, int $xp, string $finishedAt, array $extra = []): GameSession
    {
        return GameSession::create($extra + [
            'user_id' => $user->id,
            'category_id' => Category::where('slug', 'football')->value('id'),
            'status' => 'finished',
            'time_bank_ms' => 0,
            'score' => $xp,
            'xp_awarded' => $xp,
            'correct_count' => 3,
            'wrong_count' => 1,
            'best_streak' => 3,
            // Eloquent writes a Carbon's own wall clock, so convert to the app timezone first, as now() already is.
            'started_at' => Carbon::parse($finishedAt, 'Africa/Lagos')->subMinute()->setTimezone(config('app.timezone')),
            'finished_at' => Carbon::parse($finishedAt, 'Africa/Lagos')->setTimezone(config('app.timezone')),
        ]);
    }

    private function board(string $period): array
    {
        return $this->getJson("/api/leaderboard?period={$period}")->assertOk()->json('data');
    }

    public function test_it_rejects_an_unknown_period(): void
    {
        $this->getJson('/api/leaderboard?period=century')->assertStatus(422);
    }

    public function test_all_time_ranks_by_xp_and_hides_private_fields(): void
    {
        User::factory()->create(['username' => 'bo', 'xp' => 900, 'level' => 8]);
        User::factory()->create(['username' => 'cy', 'xp' => 100, 'level' => 2]);
        User::factory()->create(['username' => 'newbie', 'xp' => 0]);

        $data = $this->board('all');

        $this->assertSame(['bo', 'ada', 'cy'], array_column($data['entries'], 'username'));
        $this->assertSame([1, 2, 3], array_column($data['entries'], 'rank'));
        $this->assertSame(['rank' => 2, 'score' => 500], $data['me']);
        $this->assertSame('xp', $data['metric']);
        $this->assertSame(['rank', 'user_id', 'username', 'level', 'score'], array_keys($data['entries'][0]));
    }

    public function test_ties_go_to_the_older_account(): void
    {
        $twin = User::factory()->create(['username' => 'twin', 'xp' => 500]);

        $data = $this->board('all');

        $this->assertSame(['ada', 'twin'], array_column($data['entries'], 'username'));
        $this->assertSame(1, $data['me']['rank']);
        $this->assertSame($twin->id > $this->ada->id, true);
    }

    public function test_the_week_only_counts_rounds_finished_since_monday(): void
    {
        $bo = User::factory()->create(['username' => 'bo']);

        $this->round($this->ada, 40, '2026-11-02 08:00:00');  // Monday, counts
        $this->round($this->ada, 60, '2026-11-04 09:00:00');  // Wednesday, counts
        $this->round($bo, 500, '2026-11-01 23:00:00');        // Sunday, last week
        $this->round($bo, 30, '2026-11-03 12:00:00');
        $this->round($bo, 999, '2026-11-03 12:00:00', ['status' => 'active', 'finished_at' => null]); // unfinished

        $week = $this->board('week');
        $this->assertSame([['ada', 100], ['bo', 30]], array_map(fn ($e) => [$e['username'], $e['score']], $week['entries']));
        $this->assertSame(['rank' => 1, 'score' => 100], $week['me']);
        $this->assertNotNull($week['resets_at']);
        $this->assertStringStartsWith('2026-11-09', $week['resets_at']);

        $month = $this->board('month');
        $this->assertSame(['bo', 'ada'], array_column($month['entries'], 'username')); // 530 vs 100
    }

    public function test_someone_with_no_score_has_no_standing(): void
    {
        $data = $this->board('week');

        $this->assertSame([], $data['entries']);
        $this->assertNull($data['me']);
    }

    public function test_the_duel_board_ranks_by_rating_and_skips_players_who_never_dueled(): void
    {
        User::factory()->create(['username' => 'bo', 'duel_rating' => 1200, 'duels_won' => 3]);
        User::factory()->create(['username' => 'cy', 'duel_rating' => 1100, 'duels_lost' => 1]);

        $data = $this->board('duels'); // ada has not dueled

        $this->assertSame(['bo', 'cy'], array_column($data['entries'], 'username'));
        $this->assertSame('rating', $data['metric']);
        $this->assertNull($data['me']);
    }

    public function test_the_board_is_capped(): void
    {
        User::factory()->count(LeaderboardService::LIMIT + 5)->create(['xp' => 10]);

        $this->assertCount(LeaderboardService::LIMIT, $this->board('all')['entries']);
    }

    // ---- profiles ----------------------------------------------------

    public function test_a_profile_shows_stats_without_private_details(): void
    {
        $this->ada->forceFill(['duel_rating' => 1050, 'duels_won' => 2, 'duels_lost' => 1, 'best_streak_days' => 4])->save();
        $this->round($this->ada, 80, '2026-11-04 08:00:00');
        $this->round($this->ada, 120, '2026-11-03 08:00:00');

        $data = $this->getJson('/api/players/ada')->assertOk()->json('data');

        $this->assertSame('ada', $data['username']);
        $this->assertSame(2, $data['rounds_played']);
        $this->assertSame(8, $data['answers']);
        $this->assertSame(75, $data['accuracy']);
        $this->assertSame(120, $data['best_score']);
        $this->assertSame(3, $data['best_combo']);
        $this->assertSame('Football', $data['favourite_category']);
        $this->assertSame(4, $data['best_streak_days']);
        $this->assertSame(1, $data['rank_all_time']);
        $this->assertSame(['rating' => 1050, 'played' => 3, 'won' => 2, 'lost' => 1, 'drawn' => 0, 'win_rate' => 67], $data['duels']);

        foreach (['email', 'name', 'points', 'id', 'is_admin'] as $private) {
            $this->assertArrayNotHasKey($private, $data);
        }
    }

    public function test_a_new_player_has_an_empty_but_valid_profile(): void
    {
        User::factory()->create(['username' => 'fresh']);

        $data = $this->getJson('/api/players/fresh')->assertOk()->json('data');

        $this->assertSame(0, $data['rounds_played']);
        $this->assertNull($data['accuracy']);
        $this->assertNull($data['favourite_category']);
        $this->assertNull($data['rank_all_time']);
        $this->assertNull($data['duels']['win_rate']);
    }

    public function test_usernames_are_found_whatever_the_case_and_unknown_ones_404(): void
    {
        $this->getJson('/api/players/ADA')->assertOk()->assertJsonPath('data.username', 'ada');
        $this->getJson('/api/players/nobody')->assertNotFound();
    }
}
