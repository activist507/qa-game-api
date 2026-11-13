<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** A sign-in lasts until the player logs out, or until they stay away longer than `game.session_days`. */
class SessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['game.session_days' => 30]);
    }

    private function token(): string
    {
        return $this->postJson('/api/auth/guest')->assertCreated()->json('token');
    }

    private function me(string $token): \Illuminate\Testing\TestResponse
    {
        // Sanctum remembers the user within one test, so drop it to make each call a fresh request.
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/me');
    }

    private function stored(): PersonalAccessToken
    {
        return PersonalAccessToken::query()->latest('id')->firstOrFail();
    }

    public function test_a_new_sign_in_lasts_the_configured_number_of_days(): void
    {
        $this->token();

        $this->assertEqualsWithDelta(30, now()->diffInDays($this->stored()->expires_at, true), 0.1);
    }

    public function test_a_player_who_stays_away_too_long_is_signed_out(): void
    {
        $token = $this->token();
        $this->stored()->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->me($token)->assertUnauthorized();
    }

    public function test_coming_back_pushes_the_expiry_forward(): void
    {
        $token = $this->token();
        $this->stored()->forceFill(['expires_at' => now()->addDays(5)])->save();

        $this->me($token)->assertOk();

        $this->assertEqualsWithDelta(30, now()->diffInDays($this->stored()->fresh()->expires_at, true), 0.1);
    }

    public function test_a_recent_visit_does_not_rewrite_the_token(): void
    {
        $token = $this->token();
        $before = $this->stored()->expires_at;

        $this->me($token)->assertOk();

        $this->assertTrue($before->equalTo($this->stored()->fresh()->expires_at));
    }

    public function test_requests_made_with_a_test_double_token_still_work(): void
    {
        // Sanctum::actingAs hands the app a stand-in token that is not stored anywhere.
        \Laravel\Sanctum\Sanctum::actingAs(\App\Models\User::factory()->create());

        $this->getJson('/api/me')->assertOk();
    }

    public function test_an_old_token_with_no_expiry_gets_one_on_its_next_visit(): void
    {
        $token = $this->token();
        $this->stored()->forceFill(['expires_at' => null])->save();

        $this->me($token)->assertOk();

        $this->assertNotNull($this->stored()->fresh()->expires_at);
    }

    public function test_logging_out_ends_the_sign_in(): void
    {
        $token = $this->token();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();

        $this->me($token)->assertUnauthorized();
    }
}
