<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_stays_status_hides_environment_caches_live_count_and_enforces_rate_limit(): void
    {
        Cache::flush();
        config(['services.stays.client_id' => 'client', 'services.stays.client_secret' => 'secret']);
        Http::fake(['*' => Http::response([['id' => 'listing-1'], ['id' => 'listing-2']], 200)]);

        $this->getJson('/api/stays/status')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '10')
            ->assertJsonPath('connected', true)
            ->assertJsonPath('totalProperties', 2)
            ->assertJsonMissingPath('environment');

        $this->getJson('/api/stays/status')
            ->assertOk()
            ->assertJsonPath('totalProperties', 2);

        Http::assertSentCount(1);

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $this->getJson('/api/stays/status')->assertOk();
        }

        $this->getJson('/api/stays/status')->assertTooManyRequests();
    }

    public function test_public_stays_routes_apply_rate_limiting(): void
    {
        config(['services.stays.client_id' => '', 'services.stays.client_secret' => '']);

        $this->postJson('/api/price', [
            'listingIds' => ['JQ08G'],
            'from' => '2026-11-10',
            'to' => '2026-11-13',
            'guests' => 2,
        ])
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '30');

        Http::fake(['*' => Http::response([], 200)]);
        $this->getJson('/api/accommodations')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '60');
    }

    public function test_trust_proxies_honors_forwarded_headers_only_from_configured_proxy_and_ignores_prefix(): void
    {
        config(['trustedproxy.proxies' => '10.0.0.0/8']);

        $untrusted = $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.10',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.55',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])->getJson('/api/health');

        $untrusted->assertOk();
        $this->assertSame('198.51.100.10', request()->ip());
        $this->assertFalse(request()->isSecure());

        $trusted = $this->withServerVariables([
            'REMOTE_ADDR' => '10.0.1.5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.55',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PREFIX' => '/evil-prefix',
        ])->getJson('/api/health');

        $trusted->assertOk();
        $this->assertSame('203.0.113.55', request()->ip());
        $this->assertTrue(request()->isSecure());
        $this->assertSame('', request()->getBaseUrl());
    }
}
