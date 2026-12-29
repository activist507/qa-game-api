<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Base58;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UsernameTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_can_pick_a_name(): void
    {
        $guest = $this->postJson('/api/auth/guest')->assertCreated();

        $this->patchJson('/api/me', ['username' => '  Ada_Obi '], ['Authorization' => 'Bearer '.$guest->json('token')])
            ->assertOk()
            ->assertJsonPath('data.username', 'ada_obi')
            ->assertJsonPath('data.is_guest', true);

        $this->assertDatabaseHas('users', ['id' => $guest->json('user.id'), 'username' => 'ada_obi']);
    }

    public function test_ordinary_browsing_does_not_use_up_the_rename_limit(): void
    {
        Sanctum::actingAs(User::factory()->create());

        for ($i = 0; $i < 15; $i++) {
            $this->getJson('/api/settings')->assertOk();
        }
        $this->patchJson('/api/me', ['username' => 'ada'])->assertOk();

        for ($i = 0; $i < 9; $i++) {
            $this->patchJson('/api/me', ['username' => 'ada'])->assertOk();
        }
        $this->patchJson('/api/me', ['username' => 'ada'])->assertTooManyRequests(); // renames still have their own limit
    }

    public function test_the_home_page_does_not_use_up_the_contact_form_limit(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/api/stats')->assertOk();
        }

        $this->postJson('/api/contact', [])->assertUnprocessable(); // refused for being empty, not for too many tries
    }

    public function test_signing_in_is_required(): void
    {
        $this->patchJson('/api/me', ['username' => 'ada'])->assertUnauthorized();
    }

    public function test_bad_reserved_and_taken_names_are_refused(): void
    {
        User::factory()->create(['username' => 'taken']);
        $me = User::factory()->create(['username' => 'before']);
        Sanctum::actingAs($me);

        foreach (['', 'ab', str_repeat('a', 21), 'two words', 'émile', 'Taken', 'admin', 'Support_1', 'guest_abcde', 'guest'] as $name) {
            $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class)
                ->patchJson('/api/me', ['username' => $name])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('username');
        }

        $this->assertSame('before', $me->fresh()->username);
    }

    public function test_ordinary_names_that_only_contain_a_reserved_word_are_fine(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/me', ['username' => 'badminton_ace'])->assertOk();
        $this->patchJson('/api/me', ['username' => 'badminton_ace'])->assertOk(); // saving it again is not "taken"
    }

    public function test_nothing_else_can_be_changed_this_way(): void
    {
        $me = User::factory()->create()->refresh();
        Sanctum::actingAs($me);

        $this->patchJson('/api/me', ['username' => 'ada', 'points' => 9999, 'is_admin' => true, 'balance' => 50])->assertOk();

        $fresh = $me->fresh();
        $this->assertSame([0, false, 0], [(int) $fresh->points, (bool) $fresh->is_admin, (int) $fresh->balance]);
    }

    public function test_a_chosen_name_survives_connecting_a_wallet_but_a_generated_one_does_not(): void
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('Enable the sodium extension to run wallet tests.');
        }

        $this->assertSame('ada', $this->connectAs('ada'));
        $this->assertStringStartsNotWith('guest_', $this->connectAs(null));
    }

    /** Starts a guest, optionally renames it, connects a new wallet and returns the final username. */
    private function connectAs(?string $name): string
    {
        $this->app['auth']->forgetGuards();
        $headers = ['Authorization' => 'Bearer '.$this->postJson('/api/auth/guest')->json('token')];
        if ($name) {
            $this->patchJson('/api/me', ['username' => $name], $headers)->assertOk();
        }

        $pair = sodium_crypto_sign_keypair();
        $address = Base58::encode(sodium_crypto_sign_publickey($pair));
        $nonce = $this->postJson('/api/auth/wallet/nonce', ['address' => $address])->assertOk();

        return $this->postJson('/api/auth/wallet/verify', [
            'address' => $address,
            'nonce' => $nonce->json('nonce'),
            'signature' => base64_encode(sodium_crypto_sign_detached($nonce->json('message'), sodium_crypto_sign_secretkey($pair))),
        ], $headers)->assertOk()->json('user.username');
    }
}
