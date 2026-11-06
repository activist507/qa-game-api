<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CorsTest extends TestCase
{
    use RefreshDatabase;

    private const ALLOWED = 'https://play.example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cors.allowed_origins' => [self::ALLOWED],
            'cors.allowed_origins_patterns' => ['~^https://preview-[a-z0-9]+\.example\.dev$~'],
        ]);
    }

    private function preflight(string $origin, string $path = '/api/sessions/start', string $method = 'POST')
    {
        return $this->call('OPTIONS', $path, [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ]);
    }

    public function test_preflight_from_an_allowed_origin_is_approved(): void
    {
        $response = $this->preflight(self::ALLOWED);

        $response->assertNoContent();
        $response->assertHeader('Access-Control-Allow-Origin', self::ALLOWED);

        $headers = strtolower($response->headers->get('Access-Control-Allow-Headers'));
        $this->assertStringContainsString('authorization', $headers);
        $this->assertStringContainsString('content-type', $headers);
        $this->assertStringContainsString('POST', $response->headers->get('Access-Control-Allow-Methods'));
    }

    public function test_preflight_from_an_unknown_origin_gets_no_cors_headers(): void
    {
        $response = $this->preflight('https://evil.example.net');

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    public function test_real_requests_echo_the_specific_origin_never_a_wildcard(): void
    {
        $response = $this->getJson('/api/categories', ['Origin' => self::ALLOWED]);

        $response->assertOk();
        $response->assertHeader('Access-Control-Allow-Origin', self::ALLOWED);
        $this->assertNotSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_real_requests_from_unknown_origins_get_no_cors_headers(): void
    {
        $response = $this->getJson('/api/categories', ['Origin' => 'https://evil.example.net']);

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    public function test_origin_patterns_allow_preview_deployments(): void
    {
        $origin = 'https://preview-abc123.example.dev';

        $this->getJson('/api/categories', ['Origin' => $origin])
            ->assertHeader('Access-Control-Allow-Origin', $origin);
    }

    public function test_credentials_are_never_allowed(): void
    {
        $response = $this->getJson('/api/categories', ['Origin' => self::ALLOWED]);

        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    public function test_with_no_origins_configured_nothing_is_allowed(): void
    {
        config(['cors.allowed_origins' => [], 'cors.allowed_origins_patterns' => []]);

        $response = $this->getJson('/api/categories', ['Origin' => self::ALLOWED]);

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }
}
