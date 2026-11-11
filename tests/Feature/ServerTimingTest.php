<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServerTimingTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_in_responses_report_server_time_and_query_count(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $header = $this->getJson('/api/quests')->assertOk()->headers->get('Server-Timing');

        $this->assertMatchesRegularExpression('/^total;dur=[\d.]+, db;dur=[\d.]+;desc="\d+ queries"$/', $header);
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['game.server_timing' => false]);
        Sanctum::actingAs(User::factory()->create());

        $this->assertNull($this->getJson('/api/quests')->assertOk()->headers->get('Server-Timing'));
    }
}
