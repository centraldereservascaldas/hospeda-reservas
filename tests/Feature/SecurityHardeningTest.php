<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyAccountEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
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

    public function test_registration_does_not_enumerate_existing_emails(): void
    {
        Notification::fake();
        $existing = User::factory()->create(['email' => 'existing@example.test']);

        $newResponse = $this->postJson('/api/auth/register', [
            'name' => 'Ana Souza',
            'email' => 'new-user@example.test',
            'password' => 'unique-safe-pass-2026',
            'password_confirmation' => 'unique-safe-pass-2026',
        ])->assertCreated();

        $duplicateResponse = $this->postJson('/api/auth/register', [
            'name' => 'Outra Pessoa',
            'email' => 'EXISTING@example.test',
            'password' => 'another-safe-pass-2026',
            'password_confirmation' => 'another-safe-pass-2026',
        ])->assertCreated();

        $this->assertSame($newResponse->json(), $duplicateResponse->json());
        $this->assertSame(2, User::query()->count());
        Notification::assertNotSentTo($existing, VerifyAccountEmailNotification::class);
    }

    public function test_password_policy_enforces_max_length_and_uncompromised_check(): void
    {
        $tooLong = str_repeat('a', 129);

        $this->postJson('/api/auth/register', [
            'name' => 'Carlos Lima',
            'email' => 'carlos@example.test',
            'password' => $tooLong,
            'password_confirmation' => $tooLong,
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->postJson('/api/auth/login', [
            'email' => 'carlos@example.test',
            'password' => $tooLong,
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        config(['auth.check_uncompromised_passwords' => true]);
        $leakedPassword = 'leaked-password-sample-2026';
        $sha1 = strtoupper(sha1($leakedPassword));
        $prefix = substr($sha1, 0, 5);
        $suffix = substr($sha1, 5);
        Http::fake([
            "https://api.pwnedpasswords.com/range/{$prefix}" => Http::response("{$suffix}:42\r\n", 200),
        ]);

        $this->postJson('/api/auth/register', [
            'name' => 'Carlos Lima',
            'email' => 'carlos@example.test',
            'password' => $leakedPassword,
            'password_confirmation' => $leakedPassword,
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->postJson('/api/auth/reset-password', [
            'token' => 'dummy-token',
            'email' => 'carlos@example.test',
            'password' => $leakedPassword,
            'password_confirmation' => $leakedPassword,
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);
    }

    public function test_auth_failures_and_admin_forbidden_emit_structured_security_logs(): void
    {
        Log::spy();
        $user = User::factory()->create(['email' => 'guest@example.test']);
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertUnprocessable();

        Log::shouldHaveReceived('warning')
            ->with('auth.login.failed', \Mockery::on(fn (array $context): bool => ($context['event'] ?? null) === 'auth.login.failed'
                && ($context['reason'] ?? null) === 'invalid_credentials'
                && ($context['email_hash'] ?? null) === hash('sha256', $user->email)
                && ! array_key_exists('password', $context)
                && ! array_key_exists('email', $context)))
            ->once();

        $this->actingAs($user)
            ->getJson('/api/owner/admin/requests')
            ->assertForbidden();

        Log::shouldHaveReceived('warning')
            ->with('authz.owner_admin.forbidden', \Mockery::on(fn (array $context): bool => ($context['event'] ?? null) === 'authz.owner_admin.forbidden'
                && ($context['scope'] ?? null) === 'reviewer'
                && ($context['user_id'] ?? null) === $user->identity_uuid
                && ($context['path'] ?? null) === 'api/owner/admin/requests'))
            ->once();
    }
}
