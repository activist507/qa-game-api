<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Mail\ContactReceived;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\GameSession;
use App\Models\Question;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PublicPagesTest extends TestCase
{
    use RefreshDatabase;

    private function validMessage(array $extra = []): array
    {
        return $extra + ['name' => 'Ife', 'email' => 'ife@example.com', 'message' => 'Hello, I found a bug in the duels.'];
    }

    // ---- presence ---------------------------------------------------------

    public function test_a_signed_in_request_marks_the_player_as_seen(): void
    {
        $user = User::factory()->create();
        $this->assertNull($user->last_seen_at);

        Sanctum::actingAs($user);
        $this->getJson('/api/me')->assertOk();

        $this->assertNotNull($user->fresh()->last_seen_at);
    }

    public function test_presence_is_written_at_most_once_a_minute(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/me')->assertOk();
        $first = Carbon::parse($user->fresh()->last_seen_at);

        $this->travel(30)->seconds();
        $this->getJson('/api/me')->assertOk();
        $this->assertTrue($first->equalTo(Carbon::parse($user->fresh()->last_seen_at)), 'no second write within a minute');

        $this->travel(40)->seconds(); // 70 seconds after the first
        $this->getJson('/api/me')->assertOk();
        $this->assertTrue(Carbon::parse($user->fresh()->last_seen_at)->greaterThan($first));
    }

    public function test_presence_does_not_change_updated_at(): void
    {
        $user = User::factory()->create();
        $before = $user->updated_at;

        $this->travel(2)->minutes();
        Sanctum::actingAs($user);
        $this->getJson('/api/me')->assertOk();

        $this->assertTrue($before->equalTo($user->fresh()->updated_at));
    }

    // ---- public stats -----------------------------------------------------

    public function test_stats_are_public(): void
    {
        $this->getJson('/api/stats')->assertOk()->assertJsonStructure(['data' => ['players_online', 'players_total', 'questions_total', 'rounds_played']]);
    }

    public function test_online_counts_only_players_seen_within_the_window(): void
    {
        config(['game.presence_window_minutes' => 5]);
        User::factory()->create(['last_seen_at' => now()->subMinutes(1)]);
        User::factory()->create(['last_seen_at' => now()->subMinutes(4)]);
        User::factory()->create(['last_seen_at' => now()->subMinutes(6)]);
        User::factory()->create(['last_seen_at' => null]);

        $data = $this->getJson('/api/stats')->json('data');

        $this->assertSame(2, $data['players_online']);
        $this->assertSame(4, $data['players_total']);
    }

    public function test_stats_count_only_published_questions_and_finished_rounds(): void
    {
        $this->seed(CategorySeeder::class);
        $rows = [];
        foreach (['one', 'two', 'three'] as $n) {
            $rows[] = ['category' => 'football', 'difficulty' => 'easy', 'question' => "Question {$n}?", 'correct' => 'Right', 'incorrect' => ['A', 'B', 'C'], 'explanation' => 'x'];
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own, null, QuestionStatus::Draft);
        $this->assertSame(0, $this->getJson('/api/stats')->json('data.questions_total'));

        Cache::flush();
        Question::query()->limit(2)->update(['status' => 'published']);
        $user = User::factory()->create();
        $make = fn (string $status) => GameSession::create([
            'user_id' => $user->id, 'category_id' => Category::value('id'), 'status' => $status, 'time_bank_ms' => 0, 'score' => 0,
            'correct_count' => 0, 'wrong_count' => 0, 'best_streak' => 0, 'started_at' => now(),
        ]);
        $make('finished');
        $make('finished');
        $make('active');

        $data = $this->getJson('/api/stats')->json('data');
        $this->assertSame(2, $data['questions_total']);
        $this->assertSame(2, $data['rounds_played']);
    }

    public function test_stats_are_cached_briefly(): void
    {
        User::factory()->create();
        $this->assertSame(1, $this->getJson('/api/stats')->json('data.players_total'));

        User::factory()->create();
        $this->assertSame(1, $this->getJson('/api/stats')->json('data.players_total'), 'served from cache');

        $this->travel(31)->seconds();
        $this->assertSame(2, $this->getJson('/api/stats')->json('data.players_total'));
    }

    public function test_stats_do_not_expose_anything_about_individual_players(): void
    {
        User::factory()->create(['username' => 'secretname', 'email' => 'secret@example.com']);

        $body = $this->getJson('/api/stats')->getContent();

        $this->assertStringNotContainsString('secretname', $body);
        $this->assertStringNotContainsString('secret@example.com', $body);
    }

    // ---- contact form -----------------------------------------------------

    public function test_a_visitor_can_send_a_message_without_an_account(): void
    {
        Mail::fake();

        $this->postJson('/api/contact', $this->validMessage())->assertCreated()->assertJsonPath('data.received', true);

        $this->assertDatabaseHas('contact_messages', ['name' => 'Ife', 'email' => 'ife@example.com']);
        Mail::assertNothingSent(); // no CONTACT_TO_ADDRESS set
    }

    public function test_the_team_is_emailed_when_an_address_is_configured(): void
    {
        Mail::fake();
        config(['game.contact_to' => 'team@example.com']);

        $this->postJson('/api/contact', $this->validMessage())->assertCreated();

        Mail::assertSent(ContactReceived::class, fn ($m) => $m->hasTo('team@example.com') && $m->hasReplyTo('ife@example.com'));
    }

    public function test_a_failing_mail_server_does_not_lose_the_message_or_show_an_error(): void
    {
        config(['game.contact_to' => 'team@example.com']);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->postJson('/api/contact', $this->validMessage())->assertCreated();

        $this->assertSame(1, ContactMessage::count());
    }

    public function test_the_form_is_validated(): void
    {
        $this->postJson('/api/contact', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'message']);
        $this->postJson('/api/contact', $this->validMessage(['email' => 'not-an-email']))->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->postJson('/api/contact', $this->validMessage(['message' => 'short']))->assertUnprocessable()->assertJsonValidationErrors(['message']);
        $this->postJson('/api/contact', $this->validMessage(['message' => str_repeat('a', 2001)]))->assertUnprocessable()->assertJsonValidationErrors(['message']);

        $this->assertSame(0, ContactMessage::count());
    }

    public function test_a_filled_honeypot_is_thanked_but_not_saved(): void
    {
        Mail::fake();
        config(['game.contact_to' => 'team@example.com']);

        $this->postJson('/api/contact', $this->validMessage(['website' => 'http://spam.example']))->assertCreated();

        $this->assertSame(0, ContactMessage::count());
        Mail::assertNothingSent();
    }

    public function test_the_form_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/contact', $this->validMessage())->assertCreated();
        }

        $this->postJson('/api/contact', $this->validMessage())->assertStatus(429);
    }

    // ---- reading messages (admin) -----------------------------------------

    public function test_only_admins_can_read_messages(): void
    {
        ContactMessage::create(['name' => 'Ife', 'email' => 'ife@example.com', 'message' => 'Hello there, friend.']);

        $this->getJson('/api/admin/messages')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/messages')->assertForbidden();
        $this->postJson('/api/admin/messages/1/read')->assertForbidden();
    }

    public function test_an_admin_sees_newest_first_and_can_mark_one_read(): void
    {
        ContactMessage::create(['name' => 'Old', 'email' => 'old@example.com', 'message' => 'The first message sent.']);
        ContactMessage::create(['name' => 'New', 'email' => 'new@example.com', 'message' => 'The second message sent.']);

        $admin = User::factory()->create();
        $admin->is_admin = true;
        $admin->save();
        Sanctum::actingAs($admin);

        $res = $this->getJson('/api/admin/messages')->assertOk();
        $this->assertSame(['New', 'Old'], array_column($res->json('data'), 'name'));
        $this->assertSame(2, $res->json('unread'));
        $this->assertFalse($res->json('data.0.read'));

        $this->postJson('/api/admin/messages/2/read')->assertOk()->assertJsonPath('data.read', true);
        $this->assertSame(1, $this->getJson('/api/admin/messages')->json('unread'));
    }

    public function test_marking_a_missing_message_read_is_a_404(): void
    {
        $admin = User::factory()->create();
        $admin->is_admin = true;
        $admin->save();
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/messages/999/read')->assertNotFound();
    }
}
