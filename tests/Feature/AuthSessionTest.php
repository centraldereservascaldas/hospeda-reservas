<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetAccountPasswordNotification;
use App\Notifications\VerifyAccountEmailNotification;
use App\Notifications\WelcomeAccountNotification;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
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

    public function test_forgot_password_response_does_not_disclose_account_existence_and_reset_token_is_one_time(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()->assertJsonPath('success', true);
        Notification::assertSentTo($user, ResetAccountPasswordNotification::class);
        $token = app(PasswordBroker::class)->createToken($user);
        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'updated-password-123',
            'password_confirmation' => 'updated-password-123',
        ])->assertOk();
        $this->assertTrue(Hash::check('updated-password-123', $user->fresh()->password));
        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'another-password-123',
            'password_confirmation' => 'another-password-123',
        ])->assertUnprocessable();
        $this->postJson('/api/auth/forgot-password', ['email' => 'missing@example.test'])
            ->assertOk()->assertJsonPath('success', true);
    }

    public function test_signed_verification_marks_user_and_sends_welcome_notification(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
            'id' => $user->identity_uuid,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        $this->withoutMiddleware(PreventRequestForgery::class)->get($url)->assertRedirect('/?email_verified=1');
        $this->assertNotNull($user->fresh()->email_verified_at);
        Notification::assertSentTo($user, WelcomeAccountNotification::class);
    }
}
