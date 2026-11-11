<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Email sign-in is off in production (wallet login replaced it); these tests cover the legacy flow.
        config(['game.password_auth' => true]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ada Obi',
            'username' => 'AdaObi',
            'email' => 'ada@example.com',
            'password' => 'secret-pass-1',
            'password_confirmation' => 'secret-pass-1',
        ], $overrides);
    }

    public function test_user_can_register_and_gets_a_token(): void
    {
        $response = $this->postJson('/api/auth/register', $this->payload());

        $response->assertCreated()
            ->assertJsonPath('user.username', 'adaobi') // stored lowercase
            ->assertJsonPath('user.level', 1)
            ->assertJsonPath('user.points', 0)
            ->assertJsonStructure(['token']);

        $this->assertDatabaseHas('users', ['email' => 'ada@example.com', 'username' => 'adaobi']);
    }

    public function test_registration_rejects_duplicate_username_ignoring_case(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->postJson('/api/auth/register', $this->payload([
            'email' => 'other@example.com',
            'username' => 'ADAOBI',
        ]))->assertUnprocessable()->assertJsonValidationErrors('username');
    }

    public function test_registration_cannot_set_xp_or_points(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['xp' => 9999, 'points' => 9999, 'level' => 50]))
            ->assertCreated()
            ->assertJsonPath('user.xp', 0)
            ->assertJsonPath('user.points', 0)
            ->assertJsonPath('user.level', 1);
    }

    public function test_user_can_log_in(): void
    {
        $this->postJson('/api/auth/register', $this->payload());

        $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'secret-pass-1'])
            ->assertOk()
            ->assertJsonStructure(['user' => ['id', 'username'], 'token']);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $this->postJson('/api/auth/register', $this->payload());

        $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'nope'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_game_endpoints_require_authentication(): void
    {
        $this->postJson('/api/sessions/start', ['category' => 'football'])->assertUnauthorized();
        $this->getJson('/api/sessions/active')->assertUnauthorized();
        $this->postJson('/api/sessions/1/answer', [])->assertUnauthorized();
        $this->getJson('/api/admin/questions')->assertUnauthorized();
        $this->postJson('/api/duels/queue', ['category' => 'football'])->assertUnauthorized();
        $this->getJson('/api/duels/active')->assertUnauthorized();
        $this->getJson('/api/tournaments')->assertUnauthorized();
        $this->getJson('/api/quests')->assertUnauthorized();
        $this->postJson('/api/quests/1/claim')->assertUnauthorized();
        $this->getJson('/api/achievements')->assertUnauthorized();
        $this->postJson('/api/achievements/seen')->assertUnauthorized();
        $this->getJson('/api/leaderboard')->assertUnauthorized();
        $this->getJson('/api/players/ada')->assertUnauthorized();
        $this->postJson('/api/tournaments/1/play')->assertUnauthorized();
    }

    public function test_me_returns_the_current_user(): void
    {
        Sanctum::actingAs(User::factory()->create(['username' => 'zed']));

        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.username', 'zed');
    }

    public function test_logout_revokes_the_token(): void
    {
        $token = $this->postJson('/api/auth/register', $this->payload())->json('token');
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
