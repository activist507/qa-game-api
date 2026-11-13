<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\GameSession;
use App\Models\LedgerEntry;
use App\Models\QuestionOption;
use App\Models\Tournament;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Daily, weekly and monthly tournaments with a stake set by the admin. */
class TournamentStakeTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['game.achievements' => [], 'game.require_wallet' => false]);
        $this->freezeTime();
        $this->seed(CategorySeeder::class);

        $rows = [];
        foreach (['easy' => 15, 'medium' => 20, 'hard' => 20] as $difficulty => $count) {
            for ($i = 1; $i <= $count; $i++) {
                $rows[] = ['category' => 'football', 'difficulty' => $difficulty, 'question' => "football {$difficulty} question {$i}?",
                    'correct' => 'Right', 'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'], 'explanation' => 'Because.'];
            }
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);

        foreach (['ada', 'bo', 'cy', 'di', 'ed'] as $name) {
            $this->u[$name] = User::factory()->create(['username' => $name, 'balance' => 1000]);
        }
        $this->u['root'] = User::factory()->create(['username' => 'root', 'is_admin' => true]);
    }

    private function as(string $name): static
    {
        Sanctum::actingAs($this->u[$name]);

        return $this;
    }

    private function balance(string $name): int
    {
        return (int) User::whereKey($this->u[$name]->id)->value('balance');
    }

    /** Admin sets the daily tournament to a stake; weekly and monthly stay free. */
    private function setDaily(int $stake, int $min, int $max = 0): TestResponse
    {
        return $this->as('root')->putJson('/api/admin/settings/tournaments', [
            'daily' => ['stake' => $stake, 'min_players' => $min, 'max_players' => $max],
            'weekly' => ['stake' => 0, 'min_players' => 5, 'max_players' => 0],
            'monthly' => ['stake' => 0, 'min_players' => 5, 'max_players' => 0],
        ]);
    }

    private function daily(string $as = 'ada'): array
    {
        $open = $this->as($as)->getJson('/api/tournaments')->assertOk()->json('data.open');

        return collect($open)->firstWhere('type', 'daily');
    }

    private function join(string $name, int $id): TestResponse
    {
        return $this->as($name)->postJson("/api/tournaments/{$id}/join");
    }

    private function playRound(string $name, int $id, int $right): void
    {
        $sid = (int) $this->as($name)->postJson("/api/tournaments/{$id}/play")->assertCreated()->json('data.id');
        for ($i = 0; $i < $right; $i++) {
            $q = (int) GameSession::whereKey($sid)->value('current_question_id');
            $o = QuestionOption::where('question_id', $q)->where('is_correct', true)->firstOrFail();
            $this->as($name)->postJson("/api/sessions/{$sid}/answer", ['question_id' => $q, 'option_id' => $o->id])->assertOk();
        }
        $this->as($name)->postJson("/api/sessions/{$sid}/finish")->assertSuccessful();
    }

    private function endPeriod(): void
    {
        $this->travel(2)->days();
        $this->as('ada')->getJson('/api/tournaments')->assertOk();
    }

    private function fees(): int
    {
        return (int) LedgerEntry::whereNull('user_id')->where('type', 'fee')->sum('amount');
    }

    // ---- admin settings --------------------------------------------------

    public function test_the_admin_sets_the_stake_and_players_needed(): void
    {
        $this->setDaily(100, 3, 4)->assertOk()
            ->assertJsonPath('data.tournament_entry.daily.stake', 100)
            ->assertJsonPath('data.tournament_entry.daily.min_players', 3)
            ->assertJsonPath('data.tournament_entry.daily.max_players', 4)
            ->assertJsonPath('data.tournament_entry.weekly.stake', 0);

        $daily = $this->daily();
        $this->assertSame(100, $daily['stake']);
        $this->assertSame(5, $daily['entry_fee']);
        $this->assertSame(3, $daily['min_players']);
        $this->assertFalse($daily['started']);
    }

    public function test_a_tournament_already_open_with_nobody_in_it_picks_up_new_settings(): void
    {
        $this->assertSame(0, $this->daily()['stake']);

        $this->setDaily(500, 2)->assertOk();

        $this->assertSame(500, $this->daily()['stake']);
    }

    public function test_settings_are_checked_and_only_admins_can_change_them(): void
    {
        $this->as('ada')->putJson('/api/admin/settings/tournaments', [])->assertForbidden();
        $this->setDaily(100, 5, 3)->assertStatus(422)->assertJsonValidationErrors('daily.max_players');
        $this->setDaily(100, 1)->assertStatus(422);
        $this->setDaily(-5, 3)->assertStatus(422);
    }

    // ---- joining ---------------------------------------------------------

    public function test_joining_reserves_the_stake_and_takes_no_fee_yet(): void
    {
        $this->setDaily(100, 3);
        $id = $this->daily()['id'];

        $this->join('ada', $id)->assertCreated()->assertJsonPath('data.joined', 1)->assertJsonPath('data.me.joined', true);

        $this->assertSame(900, $this->balance('ada'));
        $this->assertSame(0, $this->fees()); // the fee is only taken when the tournament closes
    }

    public function test_a_player_cannot_join_twice_or_without_the_money_or_past_the_limit(): void
    {
        $this->setDaily(100, 2, 2);
        $id = $this->daily()['id'];

        $this->join('ada', $id)->assertCreated();
        $this->join('ada', $id)->assertStatus(409)->assertJsonPath('error', 'already_joined');
        $this->assertSame(900, $this->balance('ada'));

        User::whereKey($this->u['bo']->id)->update(['balance' => 50]);
        $this->join('bo', $id)->assertStatus(402)->assertJsonPath('error', 'insufficient_balance');

        $this->join('cy', $id)->assertCreated();
        $this->join('di', $id)->assertStatus(409)->assertJsonPath('error', 'tournament_full');
        $this->assertSame(1000, $this->balance('di'));
    }

    public function test_free_tournaments_cannot_be_joined_and_need_no_joining(): void
    {
        $this->setDaily(100, 3);
        $weekly = collect($this->as('ada')->getJson('/api/tournaments')->json('data.open'))->firstWhere('type', 'weekly');

        $this->join('ada', $weekly['id'])->assertStatus(409)->assertJsonPath('error', 'free_tournament');
        $this->as('ada')->postJson("/api/tournaments/{$weekly['id']}/play")->assertCreated();
    }

    // ---- starting --------------------------------------------------------

    public function test_nobody_can_play_until_enough_players_have_joined(): void
    {
        $this->setDaily(100, 3);
        $id = $this->daily()['id'];

        $this->as('di')->postJson("/api/tournaments/{$id}/play")->assertForbidden()->assertJsonPath('error', 'join_first');

        $this->join('ada', $id);
        $this->join('bo', $id);
        $this->as('ada')->postJson("/api/tournaments/{$id}/play")->assertStatus(409)->assertJsonPath('error', 'waiting_for_players');

        $this->join('cy', $id)->assertJsonPath('data.started', true);
        $this->as('ada')->postJson("/api/tournaments/{$id}/play")->assertCreated();
    }

    public function test_leaving_before_the_start_returns_the_whole_stake_but_not_after(): void
    {
        $this->setDaily(100, 3);
        $id = $this->daily()['id'];

        $this->join('ada', $id);
        $this->as('ada')->postJson("/api/tournaments/{$id}/leave")->assertOk();
        $this->assertSame(1000, $this->balance('ada'));

        $this->join('ada', $id)->assertCreated();
        $this->join('bo', $id);
        $this->join('cy', $id);
        $this->as('bo')->postJson("/api/tournaments/{$id}/leave")->assertStatus(409)->assertJsonPath('error', 'tournament_started');
    }

    // ---- paying out ------------------------------------------------------

    public function test_the_pool_is_shared_50_30_20_after_the_entry_fees(): void
    {
        $this->setDaily(100, 3);
        $id = $this->daily()['id'];
        foreach (['ada', 'bo', 'cy', 'di'] as $n) {
            $this->join($n, $id)->assertCreated();
        }

        $this->playRound('ada', $id, 6);
        $this->playRound('bo', $id, 4);
        $this->playRound('cy', $id, 2);
        $this->playRound('di', $id, 0);
        $this->endPeriod();

        // 4 players x (100 - 5 fee) = 380 in the pool: 190 / 114 / 76.
        $this->assertSame(900 + 190, $this->balance('ada'));
        $this->assertSame(900 + 114, $this->balance('bo'));
        $this->assertSame(900 + 76, $this->balance('cy'));
        $this->assertSame(900, $this->balance('di'));
        $this->assertSame(20, $this->fees());

        $total = array_sum(array_map(fn ($n) => $this->balance($n), ['ada', 'bo', 'cy', 'di'])) + $this->fees();
        $this->assertSame(4000, $total, 'no coin is created or lost');

        $this->as('ada')->getJson("/api/tournaments/{$id}")
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.me.rank', 1)
            ->assertJsonPath('data.me.prize_coins', 190);
    }

    public function test_if_not_enough_players_joined_everyone_is_refunded_in_full(): void
    {
        $this->setDaily(100, 3);
        $id = $this->daily()['id'];
        $this->join('ada', $id);
        $this->join('bo', $id);

        $this->endPeriod();

        $this->assertSame(1000, $this->balance('ada'));
        $this->assertSame(1000, $this->balance('bo'));
        $this->assertSame(0, $this->fees());
        $this->assertNotNull(Tournament::whereKey($id)->value('settled_at'));
    }

    public function test_if_fewer_than_two_players_scored_everyone_is_refunded_in_full(): void
    {
        $this->setDaily(100, 3);
        $id = $this->daily()['id'];
        foreach (['ada', 'bo', 'cy'] as $n) {
            $this->join($n, $id);
        }
        $this->playRound('ada', $id, 3);

        $this->endPeriod();

        foreach (['ada', 'bo', 'cy'] as $n) {
            $this->assertSame(1000, $this->balance($n));
        }
        $this->assertSame(0, $this->fees());
    }

    public function test_a_tournament_is_settled_only_once(): void
    {
        $this->setDaily(100, 3);
        $id = $this->daily()['id'];
        foreach (['ada', 'bo', 'cy'] as $n) {
            $this->join($n, $id);
        }
        $this->playRound('ada', $id, 3);
        $this->playRound('bo', $id, 2);
        $this->endPeriod();

        $after = $this->balance('ada');
        $this->endPeriod();

        $this->assertSame($after, $this->balance('ada'));
    }

    public function test_free_tournaments_still_pay_points_and_move_no_money(): void
    {
        $weekly = collect($this->as('ada')->getJson('/api/tournaments')->json('data.open'))->firstWhere('type', 'weekly');

        foreach (['ada', 'bo', 'cy'] as $i => $n) {
            $this->playRound($n, $weekly['id'], 3 - $i);
        }
        $this->travel(40)->days();
        $this->as('ada')->getJson('/api/tournaments')->assertOk();

        $this->assertSame(1000, $this->balance('ada'));
        $this->assertSame(0, LedgerEntry::count());
        $this->assertGreaterThan(0, (int) $this->u['ada']->fresh()->points);
    }
}
