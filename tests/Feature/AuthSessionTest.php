<?php

namespace Tests\Feature;

use App\Models\GuestProfile;
use App\Models\User;
use App\Notifications\ResetAccountPasswordNotification;
use App\Notifications\VerifyAccountEmailNotification;
use App\Notifications\WelcomeAccountNotification;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_stores_hashed_password_and_sends_verification_email_without_authenticating_unverified_user(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Maria Silva',
            'email' => 'MARIA@example.test',
            'password' => 'safe-password-123',
            'password_confirmation' => 'safe-password-123',
        ]);

        $response->assertCreated()->assertJsonPath('success', true);
        $user = User::query()->firstOrFail();
        $this->assertSame('maria@example.test', $user->email);
        $this->assertNotSame('safe-password-123', $user->password);
        $this->assertTrue(Hash::check('safe-password-123', $user->password));
        $this->assertNotEmpty($user->identity_uuid);
        Notification::assertSentTo($user, VerifyAccountEmailNotification::class);
        $this->getJson('/api/auth/user')->assertUnauthorized();
    }

    public function test_verified_user_can_log_in_fetch_session_and_log_out(): void
    {
        $user = User::factory()->create(['email' => 'member@example.test']);

        $this->getJson('/api/auth/csrf')->assertOk();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('user.id', $user->identity_uuid);
        $this->getJson('/api/auth/user')->assertOk()->assertJsonPath('user.email', $user->email);
        $this->getJson('/api/my-direct-booking-orders')->assertOk()->assertJsonPath('data', []);

        $this->postJson('/api/auth/logout')->assertOk();
        $this->getJson('/api/auth/user')->assertUnauthorized();
    }

    public function test_unverified_account_cannot_log_in_or_access_protected_api(): void
    {
        $user = User::factory()->unverified()->create();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertForbidden()->assertJsonPath('code', 'email_not_confirmed');
        $this->getJson('/api/my-reservations')->assertUnauthorized();
    }

    public function test_account_without_reconciled_identity_is_logged_out_and_cannot_use_the_api(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['identity_uuid' => null])->save();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertConflict()
            ->assertJsonPath('code', 'identity_migration_required');

        $this->getJson('/api/auth/user')->assertUnauthorized();
        $this->actingAs($user)->getJson('/api/auth/user')
            ->assertConflict()
            ->assertJsonPath('code', 'identity_migration_required');
    }

    public function test_stays_sync_fails_closed_when_a_legacy_profile_belongs_to_another_identity(): void
    {
        config(['services.stays.client_id' => 'client', 'services.stays.client_secret' => 'secret']);
        $user = User::factory()->create(['email' => 'member@example.test']);
        $legacyIdentity = (string) Str::uuid();
        GuestProfile::query()->create([
            'id' => $legacyIdentity,
            'full_name' => 'Member Example',
            'stays_client_id' => 'legacy-stays-client',
        ]);
        Http::preventStrayRequests();
        Http::fake(['*/booking/clients*' => Http::response([[
            '_id' => 'legacy-stays-client',
            'email' => $user->email,
            'isUser' => false,
        ]], 200)]);

        $this->withMiddleware()
            ->actingAs($user)
            ->postJson('/api/auth/sync-stays')
            ->assertConflict()
            ->assertJsonPath('code', 'guest_profile_identity_conflict');

        $this->assertDatabaseHas('guest_profiles', ['id' => $legacyIdentity, 'stays_client_id' => 'legacy-stays-client']);
        Http::assertSentCount(1);
    }

    public function test_forgot_password_response_does_not_disclose_account_existence_and_reset_token_is_one_time(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()->assertJsonPath('success', true);
        Notification::assertSentTo($user, ResetAccountPasswordNotification::class);
        $token = app(PasswordBroker::class)->createToken($user);
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'session-to-revoke',
            'user_id' => $user->getAuthIdentifier(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test-agent',
            'payload' => 'session-payload',
            'last_activity' => now()->timestamp,
        ]);
        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'updated-password-123',
            'password_confirmation' => 'updated-password-123',
        ])->assertOk();
        $this->assertTrue(Hash::check('updated-password-123', $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'session-to-revoke']);
        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'another-password-123',
            'password_confirmation' => 'another-password-123',
        ])->assertUnprocessable();
        $this->postJson('/api/auth/forgot-password', ['email' => 'missing@example.test'])
            ->assertOk()->assertJsonPath('success', true);
    }

    public function test_forgot_password_response_does_not_disclose_queue_failures(): void
    {
        Password::shouldReceive('sendResetLink')
            ->once()
            ->andThrow(new \RuntimeException('Queue unavailable'));

        $this->postJson('/api/auth/forgot-password', ['email' => 'member@example.test'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Se houver uma conta com esse e-mail, enviaremos um link para redefinir a senha.');
    }

    public function test_confirmation_can_be_resent_without_a_session_and_does_not_disclose_account_state(): void
    {
        Notification::fake();
        $unverified = User::factory()->unverified()->create();
        $verified = User::factory()->create();

        $expected = $this->postJson('/api/auth/request-verification', ['email' => strtoupper($unverified->email)])
            ->assertOk()->json();
        $this->postJson('/api/auth/request-verification', ['email' => $verified->email])->assertOk()->assertExactJson($expected);
        $this->postJson('/api/auth/request-verification', ['email' => 'missing@example.test'])->assertOk()->assertExactJson($expected);
        Notification::assertSentTo($unverified, VerifyAccountEmailNotification::class);
        Notification::assertNotSentTo($verified, VerifyAccountEmailNotification::class);
    }

    public function test_expired_and_modified_confirmation_links_do_not_verify_the_account(): void
    {
        Notification::fake();
        config(['app.url' => 'https://example.test']);
        $user = User::factory()->unverified()->create();
        $parameters = ['id' => $user->identity_uuid, 'hash' => sha1($user->email)];
        $expired = URL::temporarySignedRoute('verification.verify', now()->subMinute(), $parameters, absolute: false);
        $valid = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), $parameters, absolute: false);

        $this->getJson($expired)->assertForbidden();
        $this->getJson($valid.'&changed=1')->assertForbidden();
        $this->get($expired)->assertRedirect('https://example.test/auth/email-confirmacao?status=invalid');
        $this->get($valid.'&changed=1')->assertRedirect('https://example.test/auth/email-confirmacao?status=invalid');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_signed_verification_marks_user_and_sends_welcome_notification(): void
    {
        config(['app.url' => 'https://example.test']);
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
            'id' => $user->identity_uuid,
            'hash' => sha1($user->getEmailForVerification()),
        ], absolute: false);

        $this->get($url)->assertRedirect('https://example.test/auth/email-confirmacao?status=success');
        $this->assertNotNull($user->fresh()->email_verified_at);
        Notification::assertSentTo($user, WelcomeAccountNotification::class);
    }
}
