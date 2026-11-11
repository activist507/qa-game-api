<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\ResetPasswordLink;
use Database\Seeders\CategorySeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Email sign-in is off in production (wallet login replaced it); these tests cover the legacy flow.
        config(['game.password_auth' => true]);
        // The wallet gate has its own tests (WalletAuthTest); here users are plain factory users.
        config(['game.require_wallet' => false]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ada Obi', 'username' => 'adaobi', 'email' => 'ada@example.com',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ], $overrides);
    }

    // ---- password reset ------------------------------------------------

    public function test_a_reset_email_links_to_the_web_app(): void
    {
        config(['game.frontend_url' => 'https://play.example.com']);
        Notification::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson('/api/auth/forgot-password', ['email' => 'ada@example.com'])->assertOk();

        Notification::assertSentTo($user, ResetPasswordLink::class, function ($notification) use ($user) {
            $url = (new \ReflectionMethod($notification, 'resetUrl'))->invoke($notification, $user);

            return str_starts_with($url, 'https://play.example.com/reset-password?token=')
                && str_contains($url, 'email=ada%40example.com');
        });
    }

    public function test_asking_for_a_reset_does_not_reveal_whether_an_account_exists(): void
    {
        Notification::fake();

        $known = User::factory()->create(['email' => 'ada@example.com']);
        $a = $this->postJson('/api/auth/forgot-password', ['email' => 'ada@example.com']);
        $b = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.com']);

        $this->assertSame($a->status(), $b->status());
        $this->assertSame($a->json(), $b->json());
        Notification::assertSentToTimes($known, ResetPasswordLink::class, 1);
        Notification::assertCount(1);
    }

    public function test_the_password_can_be_reset_and_old_sessions_end(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $user->createToken('spa');
        $token = Password::createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token, 'email' => 'ada@example.com',
            'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass',
        ])->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'brand-new-pass'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'password'])->assertUnprocessable();
    }

    public function test_a_wrong_or_reused_reset_token_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $body = fn ($token) => [
            'token' => $token, 'email' => 'ada@example.com',
            'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass',
        ];

        $this->postJson('/api/auth/reset-password', $body('wrong'))->assertUnprocessable()->assertJsonValidationErrors('email');

        $token = Password::createToken($user);
        $this->postJson('/api/auth/reset-password', $body($token))->assertOk();
        $this->postJson('/api/auth/reset-password', $body($token))->assertUnprocessable(); // single use
    }

    public function test_a_weak_new_password_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson('/api/auth/reset-password', [
            'token' => Password::createToken($user), 'email' => 'ada@example.com',
            'password' => 'short', 'password_confirmation' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    // ---- email confirmation -------------------------------------------

    public function test_signing_up_sends_a_confirmation_email_and_starts_unverified(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('user.email_verified', false);

        Notification::assertSentTo(User::where('email', 'ada@example.com')->first(), VerifyEmail::class);
    }

    public function test_signing_up_still_works_if_the_email_cannot_be_sent(): void
    {
        // Any attempt to send a notification blows up, as if the mail server were down.
        Event::listen(NotificationSending::class, fn () => throw new \RuntimeException('mail server down'));

        $this->postJson('/api/auth/register', $this->payload())->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'ada@example.com']);
    }

    public function test_the_email_link_confirms_the_address_and_returns_to_the_web_app(): void
    {
        config(['game.frontend_url' => 'https://play.example.com']);
        $user = User::factory()->unverified()->create();

        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);

        $this->get($url)->assertRedirect('https://play.example.com/?verified=1');
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_a_forged_or_tampered_link_does_not_confirm_anything(): void
    {
        $user = User::factory()->unverified()->create();

        // Not signed at all.
        $this->get("/api/auth/verify-email/{$user->id}/".sha1($user->email))->assertForbidden();

        // Signed, but for a different email than the account's.
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1('someone@else.com')]);
        $this->get($url)->assertForbidden();

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_the_confirmation_email_can_be_sent_again(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/auth/email/resend')->assertOk();
        Notification::assertSentTo($user, VerifyEmail::class);

        // Already confirmed: nothing more to send.
        Notification::fake();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/auth/email/resend')->assertOk();
        Notification::assertNothingSent();
    }

    // ---- who may play competitively -----------------------------------

    public function test_unconfirmed_players_are_blocked_from_duels_and_tournaments_only_when_required(): void
    {
        Sanctum::actingAs(User::factory()->unverified()->create());

        // Off (the default): the check does not interfere. The request fails later for other reasons, not 403.
        $this->postJson('/api/duels/queue', ['category' => 'football'])->assertStatus(422);

        config(['game.require_verified_email' => true]);

        $this->postJson('/api/duels/queue', ['category' => 'football'])
            ->assertForbidden()
            ->assertJsonPath('error', 'email_not_verified');
        // A real tournament, because Laravel looks the id up before the route's own checks run.
        $this->seed(CategorySeeder::class);
        $tournament = Tournament::create([
            'type' => 'daily', 'name' => 'Daily Rush', 'category_id' => Category::first()->id,
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'question_ids' => [],
            'max_attempts' => 3, 'prize_pool' => 500,
        ]);
        $this->postJson("/api/tournaments/{$tournament->id}/play")->assertForbidden()->assertJsonPath('error', 'email_not_verified');

        // Solo play and browsing stay open.
        $this->getJson('/api/tournaments')->assertOk();
        $this->getJson('/api/categories')->assertOk();
    }

    public function test_confirmed_players_pass_the_check(): void
    {
        config(['game.require_verified_email' => true]);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/duels/queue', ['category' => 'football'])->assertStatus(422); // reaches the real handler
    }

    // ---- brute force ---------------------------------------------------

    public function test_repeated_wrong_logins_are_rate_limited(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'wrong'])->assertUnprocessable();
        }

        $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'wrong'])->assertStatus(429);
    }
}
