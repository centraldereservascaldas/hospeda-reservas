<?php

namespace Tests;

use App\Http\Middleware\RequireExistingReservationOwner;
use App\Models\User;
use App\Services\AdminEmailChallenge;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function useLegacyExistingReservationFixtures(): void
    {
        $this->withoutMiddleware(RequireExistingReservationOwner::class);
    }

    public function actingAs(AuthenticatableContract $user, $guard = null): static
    {
        parent::actingAs($user, $guard);
        if ($user instanceof User && app(AdminEmailChallenge::class)->requiresVerification($user)) {
            session()->put('hospeda_admin_email_verified_until', now()->addHours(12)->timestamp);
        }

        return $this;
    }

    protected function completeAdminEmailVerification(): void
    {
        session()->put('hospeda_admin_email_verified_until', now()->addHours(12)->timestamp);
    }

    protected function authenticateAs(string $email, string $name, ?string $identityUuid = null): User
    {
        $user = new User;
        $user->forceFill([
            'identity_uuid' => $identityUuid ?? (string) Str::uuid(),
            'name' => $name,
            'email' => mb_strtolower(trim($email)),
            'email_verified_at' => now(),
            'password' => 'test-password',
        ])->save();

        $this->actingAs($user);

        return $user;
    }
}
