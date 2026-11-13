<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\GameSession;
use App\Models\LedgerEntry;
use App\Models\QuestionOption;
use App\Models\Room;
use App\Models\Setting;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Prize rooms: 5 to 10 players, a 5% fee, and 50/30/20 for the top three. */
class RoomTest extends TestCase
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
        foreach (['football', 'crypto'] as $slug) {
            foreach (['easy' => 15, 'medium' => 20, 'hard' => 20] as $difficulty => $count) {
                for ($i = 1; $i <= $count; $i++) {
                    $rows[] = ['category' => $slug, 'difficulty' => $difficulty, 'question' => "{$slug} {$difficulty} question {$i}?",
                        'correct' => 'Right', 'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'], 'explanation' => 'Because.'];
                }
            }
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);

        foreach (['ada', 'bo', 'cy', 'di', 'ed', 'fay', 'gus', 'hal', 'ivy', 'jo', 'kim'] as $name) {
            $this->u[$name] = User::factory()->create(['username' => $name, 'balance' => 1000]);
        }
    }

    private function balance(string $name): int
    {
        return (int) User::whereKey($this->u[$name]->id)->value('balance');
    }

    private function as(string $name): static
    {
        Sanctum::actingAs($this->u[$name]);

        return $this;
    }

    private function join(string $name, int $stake = 100, string $category = 'football'): TestResponse
    {
        return $this->as($name)->postJson('/api/rooms/join', ['stake' => $stake, 'category' => $category]);
    }

    /** @param string[] $names */
    private function fill(array $names, int $stake = 100): int
    {
        $id = 0;
        foreach ($names as $n) {
            $id = (int) $this->join($n, $stake)->assertCreated()->json('data.id');
        }

        return $id;
    }

    private function roomStatus(int $id): string
    {
        return (string) Room::whereKey($id)->value('status');
    }

    private function tick(): void
    {
        $this->as('ada')->getJson('/api/rooms')->assertOk();
    }

    /** Plays the player's one round: $right correct answers, then ends it. */
    private function playRound(string $name, int $roomId, int $right): void
    {
        $sid = (int) $this->as($name)->postJson("/api/rooms/{$roomId}/play")->assertCreated()->json('data.id');
        for ($i = 0; $i < $right; $i++) {
            $q = (int) GameSession::whereKey($sid)->value('current_question_id');
            $o = QuestionOption::where('question_id', $q)->where('is_correct', true)->firstOrFail();
            $this->as($name)->postJson("/api/sessions/{$sid}/answer", ['question_id' => $q, 'option_id' => $o->id])->assertOk();
        }
        $this->as($name)->postJson("/api/sessions/{$sid}/finish")->assertSuccessful();
    }

    private function endRoom(): void
    {
        $this->travel(config('game.rooms.play_seconds') + 30)->seconds();
        $this->tick();
    }

    // ---- starting ------------------------------------------------------

    public function test_a_room_starts_when_the_timer_ends_with_enough_players(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed']);
        $this->assertSame('open', $this->roomStatus($id));
        $this->assertSame(900, $this->balance('ada'));

        $this->travel(config('game.rooms.fill_seconds') + 1)->seconds();
        $this->tick();

        $this->assertSame('running', $this->roomStatus($id));
        $this->as('ada')->getJson("/api/rooms/{$id}")->assertJsonPath('data.player_count', 5)->assertJsonPath('data.me.can_play', true);
    }

    public function test_a_full_room_starts_at_once(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed', 'fay', 'gus', 'hal', 'ivy']);
        $this->assertSame('open', $this->roomStatus($id));

        $this->join('jo')->assertCreated()->assertJsonPath('data.status', 'running')->assertJsonPath('data.player_count', 10);
    }

    public function test_the_eleventh_player_gets_a_new_room(): void
    {
        $first = $this->fill(['ada', 'bo', 'cy', 'di', 'ed', 'fay', 'gus', 'hal', 'ivy', 'jo']);
        $second = (int) $this->join('kim')->assertCreated()->json('data.id');

        $this->assertNotSame($first, $second);
        $this->assertSame('running', $this->roomStatus($first));
        $this->assertSame('open', $this->roomStatus($second));
    }

    public function test_too_few_players_means_everyone_is_refunded_in_full_and_no_fee_is_taken(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di']);
        $this->travel(config('game.rooms.fill_seconds') + 1)->seconds();
        $this->tick();

        $this->assertSame('cancelled', $this->roomStatus($id));
        // The room never started, so nobody is charged anything.
        foreach (['ada', 'bo', 'cy', 'di'] as $n) {
            $this->assertSame(1000, $this->balance($n));
        }
        $this->assertSame(0, (int) LedgerEntry::where('type', 'fee')->sum('amount'));
    }

    // ---- admin limits --------------------------------------------------

    public function test_the_admin_can_change_the_player_limits(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/settings')->assertOk()->assertJsonPath('data.rooms.min_players', 5)->assertJsonPath('data.rooms.max_players', 10);
        $this->putJson('/api/admin/settings/rooms', ['min_players' => 2, 'max_players' => 3])
            ->assertOk()->assertJsonPath('data.rooms.min_players', 2)->assertJsonPath('data.rooms.max_players', 3);

        // A new room uses the new numbers: 3 players fill it.
        $this->fill(['ada', 'bo']);
        $this->join('cy')->assertCreated()->assertJsonPath('data.status', 'running')->assertJsonPath('data.max_players', 3);
    }

    public function test_limits_must_make_sense_and_only_admins_can_change_them(): void
    {
        Sanctum::actingAs($this->u['ada']);
        $this->putJson('/api/admin/settings/rooms', ['min_players' => 2, 'max_players' => 3])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $this->putJson('/api/admin/settings/rooms', ['min_players' => 8, 'max_players' => 4])->assertStatus(422)->assertJsonValidationErrors('min_players');
        $this->putJson('/api/admin/settings/rooms', ['min_players' => 1, 'max_players' => 4])->assertStatus(422);
        $this->assertNull(Setting::find('rooms'));
    }

    public function test_an_open_room_keeps_the_limits_it_started_with(): void
    {
        $id = $this->fill(['ada', 'bo']);
        Setting::write('rooms', ['min_players' => 2, 'max_players' => 2]);

        $this->assertSame(10, (int) Room::whereKey($id)->value('max_players'));
        $this->join('cy')->assertCreated()->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'open');
    }

    // ---- prizes --------------------------------------------------------

    public function test_the_pool_pays_5_percent_to_the_house_then_50_30_20(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed']);
        $this->travel(config('game.rooms.fill_seconds') + 1)->seconds();
        $this->tick();

        $this->playRound('ada', $id, 6);
        $this->playRound('bo', $id, 4);
        $this->playRound('cy', $id, 2);
        $this->playRound('di', $id, 1);
        $this->playRound('ed', $id, 0);
        $this->endRoom();

        $this->assertSame('settled', $this->roomStatus($id));

        // Pool 500, fee 25, 475 shared. 50% = 237, 30% = 142, 20% = 95, and the odd 1 goes to first.
        $this->assertSame(900 + 238, $this->balance('ada'));
        $this->assertSame(900 + 142, $this->balance('bo'));
        $this->assertSame(900 + 95, $this->balance('cy'));
        $this->assertSame(900, $this->balance('di'));
        $this->assertSame(900, $this->balance('ed'));
        $this->assertSame(25, (int) LedgerEntry::whereNull('user_id')->where('type', 'fee')->sum('amount'));

        $total = array_sum(array_map(fn ($n) => $this->balance($n), ['ada', 'bo', 'cy', 'di', 'ed'])) + 25;
        $this->assertSame(5000, $total, 'no coin is created or lost');

        $this->as('ada')->getJson("/api/rooms/{$id}")
            ->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.me.rank', 1)
            ->assertJsonPath('data.me.payout', 238)
            ->assertJsonPath('data.fee', 25);
    }

    public function test_a_room_of_ten_pays_the_same_shares_of_the_larger_pool(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed', 'fay', 'gus', 'hal', 'ivy', 'jo'], 500);

        foreach (['ada' => 5, 'bo' => 4, 'cy' => 3, 'di' => 2] as $n => $right) {
            $this->playRound($n, $id, $right);
        }
        $this->endRoom();

        // Pool 5000, fee 250, 4750 shared: 2375 / 1425 / 950.
        $this->assertSame(500 + 2375, $this->balance('ada'));
        $this->assertSame(500 + 1425, $this->balance('bo'));
        $this->assertSame(500 + 950, $this->balance('cy'));
        $this->assertSame(250, (int) LedgerEntry::where('type', 'fee')->sum('amount'));
    }

    public function test_if_fewer_than_two_players_scored_everyone_is_refunded_in_full(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed']);
        $this->travel(config('game.rooms.fill_seconds') + 1)->seconds();
        $this->tick();

        $this->playRound('ada', $id, 3);
        $this->endRoom();

        $this->assertSame('cancelled', $this->roomStatus($id));
        foreach (['ada', 'bo', 'cy', 'di', 'ed'] as $n) {
            $this->assertSame(1000, $this->balance($n));
        }
        $this->assertSame(0, (int) LedgerEntry::where('type', 'fee')->sum('amount'));
    }

    public function test_a_room_is_settled_only_once(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed']);
        $this->travel(config('game.rooms.fill_seconds') + 1)->seconds();
        $this->tick();
        $this->playRound('ada', $id, 3);
        $this->playRound('bo', $id, 2);
        $this->endRoom();

        $after = $this->balance('ada');
        $this->tick();
        $this->tick();

        $this->assertSame($after, $this->balance('ada'));
        $this->assertSame(1, LedgerEntry::where('type', 'fee')->count()); // taken once, when the room closed
    }

    // ---- rules ---------------------------------------------------------

    public function test_an_unaffordable_stake_is_refused_and_changes_nothing(): void
    {
        $this->join('ada', 5000)->assertStatus(402)->assertJsonPath('error', 'insufficient_balance');
        $this->assertSame(0, Room::count());
        $this->assertSame(1000, $this->balance('ada'));
    }

    public function test_only_listed_stakes_are_accepted(): void
    {
        $this->join('ada', 123)->assertStatus(422)->assertJsonPath('error', 'invalid_stake');
    }

    public function test_many_rooms_can_be_open_at_the_same_time_one_per_stake_and_category(): void
    {
        $a = (int) $this->join('ada', 100, 'football')->assertCreated()->json('data.id');
        $b = (int) $this->join('bo', 100, 'crypto')->assertCreated()->json('data.id');
        $c = (int) $this->join('cy', 500, 'football')->assertCreated()->json('data.id');
        $d = (int) $this->join('di', 100, 'football')->assertCreated()->json('data.id');

        $this->assertSame($a, $d); // same stake and category share a room
        $this->assertCount(3, array_unique([$a, $b, $c])); // anything different gets its own room
        $this->assertSame(3, Room::where('status', 'open')->count());
        $this->assertSame('crypto', $this->as('bo')->getJson("/api/rooms/{$b}")->json('data.category.slug'));
    }

    public function test_the_player_picks_the_category(): void
    {
        $this->join('ada', 100, 'crypto')->assertCreated()->assertJsonPath('data.category.slug', 'crypto');
        $this->join('bo', 100, 'nope')->assertStatus(422)->assertJsonPath('error', 'unknown_category');
        // A real category with too few questions cannot open a room, and nothing is charged.
        $this->join('cy', 100, 'general-knowledge')->assertStatus(422)->assertJsonPath('error', 'not_enough_questions');
        $this->assertSame(1000, $this->balance('cy'));
    }

    public function test_a_player_cannot_be_in_two_rooms(): void
    {
        $this->join('ada')->assertCreated();
        $this->join('ada', 500)->assertStatus(409)->assertJsonPath('error', 'already_in_room');
        $this->assertSame(900, $this->balance('ada'));
    }

    public function test_leaving_before_the_start_returns_the_whole_stake(): void
    {
        $id = $this->fill(['ada', 'bo']);

        $this->as('bo')->postJson("/api/rooms/{$id}/leave")->assertOk();

        $this->assertSame(1000, $this->balance('bo')); // nothing is charged before the room starts
        $this->as('ada')->getJson("/api/rooms/{$id}")->assertJsonPath('data.player_count', 1);
    }

    public function test_leaving_after_the_start_is_not_allowed(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed']);
        $this->travel(config('game.rooms.fill_seconds') + 1)->seconds();
        $this->tick();

        $this->as('bo')->postJson("/api/rooms/{$id}/leave")->assertStatus(409)->assertJsonPath('error', 'room_started');
        $this->assertSame(900, $this->balance('bo'));
    }

    public function test_only_members_can_play_and_only_once(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed']);
        $this->travel(config('game.rooms.fill_seconds') + 1)->seconds();
        $this->tick();

        $this->as('fay')->postJson("/api/rooms/{$id}/play")->assertForbidden()->assertJsonPath('error', 'not_in_room');

        $this->playRound('ada', $id, 1);
        $this->as('ada')->postJson("/api/rooms/{$id}/play")->assertStatus(409)->assertJsonPath('error', 'no_attempts_left');
    }

    public function test_a_room_cannot_be_played_before_it_starts(): void
    {
        $id = $this->fill(['ada', 'bo']);
        $this->as('ada')->postJson("/api/rooms/{$id}/play")->assertStatus(409)->assertJsonPath('error', 'room_not_running');
    }

    public function test_room_tournaments_stay_out_of_the_free_tournament_list_and_cannot_be_played_directly(): void
    {
        $id = $this->fill(['ada', 'bo', 'cy', 'di', 'ed']);
        $this->travel(config('game.rooms.fill_seconds') + 1)->seconds();
        $this->tick();
        $tid = (int) Room::whereKey($id)->value('tournament_id');

        $list = $this->as('ada')->getJson('/api/tournaments')->assertOk()->json('data.open');
        $this->assertNotContains($tid, array_column($list, 'id'));
        $this->as('fay')->postJson("/api/tournaments/{$tid}/play")->assertStatus(409);
    }

    public function test_guests_cannot_join_rooms(): void
    {
        config(['game.require_wallet' => true]);
        $guest = User::factory()->create(['is_guest' => true, 'balance' => 1000]);
        Sanctum::actingAs($guest);

        $this->postJson('/api/rooms/join', ['stake' => 100, 'category' => 'football'])->assertForbidden()->assertJsonPath('error', 'wallet_required');
    }

    public function test_the_wallet_endpoint_shows_balance_and_history(): void
    {
        $this->join('ada')->assertCreated();

        $this->as('ada')->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', 900)
            ->assertJsonPath('data.history.0.type', 'stake')
            ->assertJsonPath('data.history.0.amount', -100)
            ->assertJsonPath('data.fees.room_percent', 5)
            ->assertJsonPath('data.fees.duel_percent', 10);
    }

    // ---- tournaments or rooms -------------------------------------------

    public function test_the_admin_can_switch_the_lobby_between_rooms_and_tournaments(): void
    {
        $this->as('ada')->getJson('/api/settings')->assertOk()->assertJsonPath('data.competition_mode', 'both');

        $this->as('ada')->getJson('/api/tournaments')->assertOk();
        $tid = (int) \App\Models\Tournament::where('type', 'daily')->value('id');

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $this->putJson('/api/admin/settings/mode', ['mode' => 'rooms'])->assertOk()->assertJsonPath('data.competition_mode', 'rooms');

        // Rooms only: tournaments list nothing and cannot be played, rooms still work.
        $this->as('ada')->getJson('/api/tournaments')->assertOk()->assertJsonPath('data.open', []);
        $this->as('ada')->postJson("/api/tournaments/{$tid}/play")->assertStatus(409)->assertJsonPath('error', 'tournaments_off');
        $this->join('ada')->assertCreated();

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $this->putJson('/api/admin/settings/mode', ['mode' => 'tournaments'])->assertOk();

        // Tournaments only: new rooms are refused.
        $this->join('bo')->assertStatus(409)->assertJsonPath('error', 'rooms_off');
        $this->assertSame(1000, $this->balance('bo'));
        $this->as('ada')->getJson('/api/tournaments')->assertOk();
        $this->assertNotEmpty($this->getJson('/api/tournaments')->json('data.open'));
    }

    public function test_the_mode_must_be_valid_and_only_admins_can_change_it(): void
    {
        $this->as('ada')->putJson('/api/admin/settings/mode', ['mode' => 'rooms'])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $this->putJson('/api/admin/settings/mode', ['mode' => 'everything'])->assertStatus(422);
    }
}
