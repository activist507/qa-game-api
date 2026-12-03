<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\LedgerEntry;
use App\Models\Setting;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The admin's wallet switch: live means wallets and real stakes, off means free practice for everyone. */
class WalletModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The wallet requirement is on, as in production. The switch is what turns it off.
        config(['game.achievements' => [], 'game.require_wallet' => true]);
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
    }

    private function guest(): User
    {
        return User::factory()->create(['is_guest' => true, 'wallet_address' => null, 'balance' => 0]);
    }

    private function player(int $balance = 1000): User
    {
        return User::factory()->create(['wallet_address' => 'Wallet'.str_repeat((string) random_int(1, 9), 38), 'balance' => $balance]);
    }

    private function admin(): static
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        return $this;
    }

    private function practice(): void
    {
        Setting::write('wallet_live', false);
    }

    public function test_live_is_the_default_and_guests_still_need_a_wallet(): void
    {
        Sanctum::actingAs($this->guest());

        $this->postJson('/api/duels/queue', ['category' => 'football', 'stake' => 0])
            ->assertForbidden()->assertJsonPath('error', 'wallet_required');
        $this->getJson('/api/settings')->assertJsonPath('data.wallet_live', true);
    }

    public function test_in_practice_mode_a_guest_can_play_a_free_duel_and_room(): void
    {
        $this->practice();
        $guest = $this->guest();
        Sanctum::actingAs($guest);

        $this->postJson('/api/duels/queue', ['category' => 'football', 'stake' => 0])->assertOk();
        $this->deleteJson('/api/duels/queue')->assertOk();

        $this->postJson('/api/rooms/join', ['category' => 'football', 'stake' => 0])
            ->assertCreated()->assertJsonPath('data.stake', 0);

        $this->assertSame(0, (int) $guest->fresh()->balance);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_in_practice_mode_stakes_are_refused(): void
    {
        $this->practice();
        Sanctum::actingAs($this->player());

        $this->postJson('/api/duels/queue', ['category' => 'football', 'stake' => 100])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_stake');
        $this->postJson('/api/rooms/join', ['category' => 'football', 'stake' => 100])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_stake');
    }

    public function test_free_rooms_are_not_offered_while_live(): void
    {
        Sanctum::actingAs($this->player());

        $this->postJson('/api/rooms/join', ['category' => 'football', 'stake' => 0])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_stake');
    }

    public function test_the_public_settings_report_practice_mode_and_hide_referrals(): void
    {
        $this->practice();
        Sanctum::actingAs($this->guest());

        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('data.wallet_live', false)
            ->assertJsonPath('data.referral_percent', 0);
        $this->getJson('/api/rooms')->assertOk()->assertJsonPath('data.stakes', [0]);
    }

    public function test_only_an_admin_can_flip_the_switch(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->putJson('/api/admin/settings/wallet', ['live' => false])->assertForbidden();

        $this->admin()->putJson('/api/admin/settings/wallet', [])->assertStatus(422);

        $this->admin()->putJson('/api/admin/settings/wallet', ['live' => false])
            ->assertOk()->assertJsonPath('data.wallet_live', false);
        $this->assertFalse((bool) Setting::read('wallet_live'));

        $this->admin()->putJson('/api/admin/settings/wallet', ['live' => true])
            ->assertOk()->assertJsonPath('data.wallet_live', true);
    }

    public function test_a_stake_already_held_comes_back_after_switching_to_practice(): void
    {
        $ada = $this->player();
        Sanctum::actingAs($ada);
        $this->postJson('/api/duels/queue', ['category' => 'football', 'stake' => 100])->assertOk();
        $this->assertSame(900, (int) $ada->fresh()->balance);

        $this->admin()->putJson('/api/admin/settings/wallet', ['live' => false])->assertOk();

        Sanctum::actingAs($ada);
        $this->deleteJson('/api/duels/queue')->assertOk();
        $this->assertSame(1000, (int) $ada->fresh()->balance);
    }

    public function test_tournaments_nobody_has_joined_turn_free_in_practice_and_return_when_live(): void
    {
        $this->admin()->putJson('/api/admin/settings/tournaments', [
            'daily' => ['stake' => 100, 'min_players' => 3, 'max_players' => 0],
            'weekly' => ['stake' => 0, 'min_players' => 3, 'max_players' => 0],
            'monthly' => ['stake' => 0, 'min_players' => 3, 'max_players' => 0],
        ])->assertOk();

        $daily = fn () => collect($this->getJson('/api/tournaments')->assertOk()->json('data.open'))->firstWhere('type', 'daily');

        $this->assertSame(100, $daily()['stake']);

        $this->admin()->putJson('/api/admin/settings/wallet', ['live' => false])->assertOk();
        Sanctum::actingAs($this->guest());
        $this->assertSame(0, $daily()['stake']);

        $this->admin()->putJson('/api/admin/settings/wallet', ['live' => true])->assertOk();
        Sanctum::actingAs($this->guest());
        $this->assertSame(100, $daily()['stake']);
    }

    public function test_a_guest_can_play_a_free_tournament_in_practice_mode_and_no_coins_move(): void
    {
        $this->practice();
        Sanctum::actingAs($this->guest());

        $weekly = collect($this->getJson('/api/tournaments')->assertOk()->json('data.open'))->firstWhere('type', 'weekly');
        $this->postJson("/api/tournaments/{$weekly['id']}/play")->assertCreated();

        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_referral_codes_are_not_attached_in_practice_mode(): void
    {
        $this->practice();
        $referrer = User::factory()->create(['referral_code' => 'ABCD2345']);
        $friend = User::factory()->create();

        app(\App\Services\ReferralService::class)->attach($friend, 'ABCD2345');

        $this->assertNull($friend->fresh()->referred_by);
        $this->assertNotNull($referrer->fresh()->referral_code);
    }
}
