<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Base58;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('Enable the sodium extension in php.ini (extension=sodium) to run wallet tests.');
        }
    }

    /** @return array{0: string, 1: string} [address, secret key] */
    private function wallet(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [Base58::encode(sodium_crypto_sign_publickey($pair)), sodium_crypto_sign_secretkey($pair)];
    }

    private function signIn(string $address, string $secret, ?string $token = null)
    {
        $nonce = $this->postJson('/api/auth/wallet/nonce', ['address' => $address])->assertOk();
        $signature = base64_encode(sodium_crypto_sign_detached($nonce->json('message'), $secret));
        $headers = $token ? ['Authorization' => 'Bearer '.$token] : [];

        return $this->postJson('/api/auth/wallet/verify', [
            'address' => $address,
            'nonce' => $nonce->json('nonce'),
            'signature' => $signature,
        ], $headers);
    }

    public function test_connecting_a_wallet_creates_a_player_with_a_token(): void
    {
        [$address, $secret] = $this->wallet();

        $this->signIn($address, $secret)
            ->assertOk()
            ->assertJsonPath('user.wallet_address', $address)
            ->assertJsonPath('user.is_guest', false)
            ->assertJsonStructure(['token']);

        $this->assertSame(1, User::where('wallet_address', $address)->count());
    }

    public function test_signing_in_again_returns_the_same_player(): void
    {
        [$address, $secret] = $this->wallet();

        $first = $this->signIn($address, $secret)->json('user.id');
        $second = $this->signIn($address, $secret)->json('user.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, User::count());
    }

    public function test_a_wrong_signature_is_rejected(): void
    {
        [$address] = $this->wallet();
        [, $otherSecret] = $this->wallet();

        $this->signIn($address, $otherSecret)->assertStatus(422)->assertJsonValidationErrors('signature');
        $this->assertSame(0, User::count());
    }

    public function test_a_nonce_cannot_be_reused(): void
    {
        [$address, $secret] = $this->wallet();
        $nonce = $this->postJson('/api/auth/wallet/nonce', ['address' => $address]);
        $payload = [
            'address' => $address,
            'nonce' => $nonce->json('nonce'),
            'signature' => base64_encode(sodium_crypto_sign_detached($nonce->json('message'), $secret)),
        ];

        $this->postJson('/api/auth/wallet/verify', $payload)->assertOk();
        $this->postJson('/api/auth/wallet/verify', $payload)->assertStatus(422)->assertJsonValidationErrors('nonce');
    }

    public function test_a_nonce_for_one_address_cannot_sign_in_another(): void
    {
        [$a, $secretA] = $this->wallet();
        [$b] = $this->wallet();
        $nonce = $this->postJson('/api/auth/wallet/nonce', ['address' => $a]);

        $this->postJson('/api/auth/wallet/verify', [
            'address' => $b,
            'nonce' => $nonce->json('nonce'),
            'signature' => base64_encode(sodium_crypto_sign_detached($nonce->json('message'), $secretA)),
        ])->assertStatus(422);
    }

    public function test_invalid_addresses_are_rejected(): void
    {
        $this->postJson('/api/auth/wallet/nonce', ['address' => 'not-a-wallet'])->assertStatus(422)->assertJsonValidationErrors('address');
        $this->postJson('/api/auth/wallet/nonce', [])->assertStatus(422);
    }

    public function test_a_guest_keeps_their_progress_when_they_connect_a_wallet(): void
    {
        [$address, $secret] = $this->wallet();
        $guest = $this->postJson('/api/auth/guest')->assertCreated()->assertJsonPath('user.is_guest', true);

        $user = $this->signIn($address, $secret, $guest->json('token'))->assertOk();

        $this->assertSame($guest->json('user.id'), $user->json('user.id'));
        $this->assertFalse($user->json('user.is_guest'));
        $this->assertSame(1, User::count());
    }

    public function test_guests_cannot_join_duels_or_tournaments_but_wallet_players_pass_the_gate(): void
    {
        $guest = $this->postJson('/api/auth/guest')->json('token');

        $this->postJson('/api/duels/queue', [], ['Authorization' => 'Bearer '.$guest])
            ->assertForbidden()->assertJsonPath('error', 'wallet_required');

        [$address, $secret] = $this->wallet();
        $token = $this->signIn($address, $secret)->json('token');

        // Past the wallet gate the request is judged on its own merits (here: no category), not refused for the wallet.
        $response = $this->postJson('/api/duels/queue', [], ['Authorization' => 'Bearer '.$token]);
        $this->assertNotSame('wallet_required', $response->json('error'));
    }

    public function test_listed_admin_wallets_become_admins(): void
    {
        [$address, $secret] = $this->wallet();
        config(['game.admin_wallets' => [$address]]);

        $this->signIn($address, $secret)->assertJsonPath('user.is_admin', true);

        [$other, $otherSecret] = $this->wallet();
        $this->signIn($other, $otherSecret)->assertJsonPath('user.is_admin', false);
    }

    public function test_email_signup_and_login_are_switched_off(): void
    {
        $this->postJson('/api/auth/register', [])->assertNotFound()->assertJsonPath('error', 'password_auth_disabled');
        $this->postJson('/api/auth/login', [])->assertNotFound();
    }

    public function test_me_works_for_a_wallet_player(): void
    {
        [$address, $secret] = $this->wallet();
        $user = User::findOrFail($this->signIn($address, $secret)->json('user.id'));
        Sanctum::actingAs($user);

        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.wallet_address', $address);
    }
}
