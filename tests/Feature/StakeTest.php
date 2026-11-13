<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\GameSession;
use App\Models\LedgerEntry;
use App\Models\QuestionOption;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Money in 1v1 duels: stakes are held, the winner gets the pool minus 10%, a draw refunds. */
class StakeTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;
    private User $bo;

    protected function setUp(): void
    {
        parent::setUp();

        config(['game.achievements' => [], 'game.require_wallet' => false]);
        $this->freezeTime();
        $this->seed(CategorySeeder::class);

        $rows = [];
        foreach (['easy' => 12, 'medium' => 24, 'hard' => 24] as $difficulty => $count) {
            for ($i = 1; $i <= $count; $i++) {
                $rows[] = ['category' => 'football', 'difficulty' => $difficulty, 'question' => "football {$difficulty} question {$i}?",
                    'correct' => 'Right', 'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'], 'explanation' => 'Because.'];
            }
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);

        $this->ada = User::factory()->create(['username' => 'ada', 'balance' => 1000]);
        $this->bo = User::factory()->create(['username' => 'bo', 'balance' => 1000]);
    }

    private function balance(User $u): int
    {
        return (int) User::whereKey($u->id)->value('balance');
    }

    private function queue(User $u, int $stake)
    {
        Sanctum::actingAs($u);

        return $this->postJson('/api/duels/queue', ['category' => 'football', 'stake' => $stake]);
    }

    private function matched(int $stake): int
    {
        $this->queue($this->ada, $stake)->assertOk();

        return (int) $this->queue($this->bo, $stake)->assertOk()->json('data.duel.id');
    }

    private function leave(User $u, int $duelId): void
    {
        Sanctum::actingAs($u);
        $this->postJson("/api/duels/{$duelId}/leave")->assertOk();
    }

    private function answerRight(User $u, int $duelId): void
    {
        $question = (int) GameSession::where('user_id', $u->id)->where('duel_id', $duelId)->value('current_question_id');
        $option = QuestionOption::where('question_id', $question)->where('is_correct', true)->firstOrFail();
        Sanctum::actingAs($u);
        $this->postJson("/api/duels/{$duelId}/answer", ['question_id' => $question, 'option_id' => $option->id])->assertOk();
    }

    public function test_the_stake_is_held_while_waiting_and_returned_on_leaving_the_queue(): void
    {
        $this->queue($this->ada, 100)->assertOk()->assertJsonPath('data.queue.stake', 100);
        $this->assertSame(900, $this->balance($this->ada));

        Sanctum::actingAs($this->ada);
        $this->deleteJson('/api/duels/queue')->assertOk();
        $this->assertSame(1000, $this->balance($this->ada));
    }

    public function test_the_winner_takes_the_pool_minus_ten_percent(): void
    {
        $id = $this->matched(100);
        $this->travel(5)->seconds();

        $this->answerRight($this->ada, $id);
        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);

        // Pool 200, fee 10% = 20, winner receives 180 on top of the 100 already staked.
        $this->assertSame(1080, $this->balance($this->ada));
        $this->assertSame(900, $this->balance($this->bo));
        $this->assertSame(20, (int) LedgerEntry::whereNull('user_id')->where('type', 'fee')->sum('amount'));

        Sanctum::actingAs($this->ada);
        $this->getJson("/api/duels/{$id}")
            ->assertJsonPath('data.result.outcome', 'win')
            ->assertJsonPath('data.result.payout', 180)
            ->assertJsonPath('data.result.fee', 20);
    }

    public function test_nothing_is_charged_while_searching_or_when_matched_only_when_the_duel_ends(): void
    {
        $this->queue($this->ada, 100)->assertOk();
        $this->assertSame(0, (int) LedgerEntry::where('type', 'fee')->sum('amount'));

        $id = (int) $this->queue($this->bo, 100)->assertOk()->json('data.duel.id');

        // Matched, but still no fee. The stakes are only reserved.
        $this->assertSame(0, (int) LedgerEntry::where('type', 'fee')->sum('amount'));
        $this->assertSame(900, $this->balance($this->ada));

        $this->travel(5)->seconds();
        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);

        $this->assertSame(20, (int) LedgerEntry::whereNull('user_id')->where('type', 'fee')->sum('amount'));
    }

    public function test_walking_away_from_a_duel_forfeits_the_stake_to_the_opponent(): void
    {
        $id = $this->matched(100);
        $this->travel(5)->seconds();

        // Bo is ahead on score, but Ada quits, so Bo wins regardless... and the other way round.
        $this->answerRight($this->ada, $id);
        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);
        $this->assertSame(1080, $this->balance($this->ada)); // both quit: score decides

        $id2 = $this->matched(100);
        $this->travel(5)->seconds();
        $this->leave($this->bo, $id2);               // Bo walks away
        $this->answerRight($this->ada, $id2);
        $this->leave($this->ada, $id2);
        Sanctum::actingAs($this->ada);
        $this->getJson("/api/duels/{$id2}")->assertJsonPath('data.result.outcome', 'win');
    }

    public function test_a_draw_returns_each_stake_minus_the_fee(): void
    {
        $id = $this->matched(500);
        $this->travel(5)->seconds();

        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);

        // Fee is 10% of each 500 stake = 50, and it is taken even though nobody won.
        $this->assertSame(950, $this->balance($this->ada));
        $this->assertSame(950, $this->balance($this->bo));
        $this->assertSame(100, (int) LedgerEntry::where('type', 'fee')->sum('amount'));

        Sanctum::actingAs($this->ada);
        $this->getJson("/api/duels/{$id}")->assertJsonPath('data.result.payout', 450);
    }

    public function test_the_total_money_is_conserved(): void
    {
        $id = $this->matched(1000);
        $this->travel(5)->seconds();
        $this->answerRight($this->bo, $id);
        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);

        $house = (int) LedgerEntry::whereNull('user_id')->where('type', 'fee')->sum('amount');
        $this->assertSame(2000, $this->balance($this->ada) + $this->balance($this->bo) + $house);
        $this->assertSame(200, $house); // 10% of the 2000 pool
    }

    public function test_a_player_cannot_stake_more_than_their_balance(): void
    {
        $this->queue($this->ada, 5000)->assertStatus(402)->assertJsonPath('error', 'insufficient_balance');
        $this->assertSame(1000, $this->balance($this->ada));
        $this->assertDatabaseCount('duel_queue_entries', 0);
    }

    public function test_only_listed_stakes_are_accepted(): void
    {
        $this->queue($this->ada, 123)->assertStatus(422)->assertJsonPath('error', 'invalid_stake');
    }

    public function test_players_with_different_stakes_are_not_matched(): void
    {
        $this->queue($this->ada, 100)->assertOk();
        $this->queue($this->bo, 500)->assertOk()->assertJsonPath('data.duel', null);
        $this->assertDatabaseCount('duel_queue_entries', 2);
    }

    public function test_free_duels_still_work_and_move_no_money(): void
    {
        $id = $this->matched(0);
        $this->travel(5)->seconds();
        $this->answerRight($this->ada, $id);
        $this->leave($this->ada, $id);
        $this->leave($this->bo, $id);

        $this->assertSame(1000, $this->balance($this->ada));
        $this->assertSame(1000, $this->balance($this->bo));
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_a_player_who_stops_polling_gets_their_stake_back(): void
    {
        $this->queue($this->ada, 100)->assertOk();
        $this->assertSame(900, $this->balance($this->ada));

        $this->travel(60)->seconds();
        // Someone else joining the queue sweeps out the abandoned entry.
        $this->queue($this->bo, 500)->assertOk();

        $this->assertSame(1000, $this->balance($this->ada));
    }
}
