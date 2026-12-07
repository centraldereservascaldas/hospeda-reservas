<?php

namespace Tests;

use App\Http\Middleware\RequireExistingReservationOwner;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function useLegacyExistingReservationFixtures(): void
    {
        $this->withoutMiddleware(RequireExistingReservationOwner::class);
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
