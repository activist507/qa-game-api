<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Admins choose which stake amounts players can pick for duels and prize rooms. */
class StakeAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['game.require_wallet' => false]);
        $this->seed(CategorySeeder::class);
    }

    private function admin(): static
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        return $this;
    }

    private function amounts(array $rows): array
    {
        return array_map(fn ($r) => $r['amount'].($r['enabled'] ? '' : '-off'), $rows);
    }

    public function test_defaults_come_from_config_until_an_admin_changes_them(): void
    {
        $data = $this->admin()->getJson('/api/admin/settings')->assertOk()->json('data.stakes');

        $this->assertSame(['100', '500', '1000', '5000'], $this->amounts($data['room']));
        $this->assertSame(['100', '500', '1000', '5000'], $this->amounts($data['duel']));
    }

    public function test_admin_can_add_switch_off_and_remove_a_room_stake(): void
    {
        $this->admin();
        $this->putJson('/api/admin/settings/stakes', ['kind' => 'room', 'stakes' => [
            ['amount' => 2500, 'enabled' => true],
            ['amount' => 100, 'enabled' => true],
            ['amount' => 500, 'enabled' => false],
        ]])->assertOk();

        $data = $this->getJson('/api/admin/settings')->json('data.stakes');
        $this->assertSame(['100', '500-off', '2500'], $this->amounts($data['room']));

        // Players only see the switched-on amounts, in order.
        $this->assertSame([100, 2500], $this->getJson('/api/rooms')->json('data.stakes'));
        $this->assertSame([100, 2500], $this->getJson('/api/wallet')->json('data.stakes.room'));
    }

    public function test_a_switched_off_stake_cannot_be_joined(): void
    {
        $this->admin();
        $this->putJson('/api/admin/settings/stakes', ['kind' => 'room', 'stakes' => [
            ['amount' => 100, 'enabled' => true], ['amount' => 500, 'enabled' => false],
        ]])->assertOk();

        $player = User::factory()->create(['balance' => 1000]);
        Sanctum::actingAs($player);
        $this->postJson('/api/rooms/join', ['stake' => 500, 'category' => 'football'])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_stake');
        $this->assertSame(1000, (int) $player->fresh()->balance);
    }

    public function test_duels_always_offer_a_free_game_and_follow_the_admin_list(): void
    {
        $this->admin();
        $this->putJson('/api/admin/settings/stakes', ['kind' => 'duel', 'stakes' => [['amount' => 250]]])->assertOk();

        $this->assertSame([0, 250], $this->getJson('/api/wallet')->json('data.stakes.duel'));
    }

    public function test_at_least_one_room_stake_must_stay_on(): void
    {
        $this->admin();
        $this->putJson('/api/admin/settings/stakes', ['kind' => 'room', 'stakes' => []])->assertStatus(422);
        $this->putJson('/api/admin/settings/stakes', ['kind' => 'room', 'stakes' => [['amount' => 100, 'enabled' => false]]])->assertStatus(422);
        $this->assertSame([100, 500, 1000, 5000], $this->getJson('/api/rooms')->json('data.stakes'));
    }

    public function test_bad_amounts_are_rejected(): void
    {
        $this->admin();
        foreach ([0, -5, 'abc', 1.5] as $bad) {
            $this->putJson('/api/admin/settings/stakes', ['kind' => 'room', 'stakes' => [['amount' => $bad]]])->assertStatus(422);
        }
        $this->putJson('/api/admin/settings/stakes', ['kind' => 'room', 'stakes' => [['amount' => 100], ['amount' => 100]]])->assertStatus(422);
        $this->putJson('/api/admin/settings/stakes', ['kind' => 'bogus', 'stakes' => [['amount' => 100]]])->assertStatus(422);
    }

    public function test_only_admins_can_change_stakes(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->putJson('/api/admin/settings/stakes', ['kind' => 'room', 'stakes' => [['amount' => 100]]])->assertForbidden();
    }
}
