<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\AdminLoginCodeNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

class AdminEmailChallenge
{
    public function start(User $user, string $sessionId): void
    {
        $cache = Cache::store();
        $code = (string) random_int(100000, 999999);
        $cache->put($this->challengeKey($user), [
            'hash' => Hash::make($code),
            'session' => hash('sha256', $sessionId),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ], now()->addMinutes(10));

        try {
            Notification::route('mail', $user->email)->notify(new AdminLoginCodeNotification($code));
        } catch (\Throwable $exception) {
            $cache->forget($this->challengeKey($user));

            throw $exception;
        }
    }

    public function verify(User $user, string $sessionId, string $code): bool
    {
        $cache = Cache::store();
        $key = $this->challengeKey($user);
        $challenge = $cache->get($key);
        if (! is_array($challenge) || ($challenge['session'] ?? null) !== hash('sha256', $sessionId)
            || ! is_string($challenge['hash'] ?? null) || (int) ($challenge['attempts'] ?? 0) >= 5
            || (int) ($challenge['expires_at'] ?? 0) <= now()->timestamp) {
            return false;
        }
        if (! Hash::check($code, $challenge['hash'])) {
            $challenge['attempts'] = (int) $challenge['attempts'] + 1;
            if ($challenge['attempts'] >= 5) {
                $cache->forget($key);
            } else {
                $cache->put($key, $challenge, now()->setTimestamp((int) $challenge['expires_at']));
            }

            return false;
        }

        $cache->forget($key);

        return true;
    }

    public function clear(User $user): void
    {
        Cache::store()->forget($this->challengeKey($user));
    }

    public function isAdministrative(User $user): bool
    {
        return $this->isConfiguredAdministrator($user)
            || app(HospedaAdminAccess::class)->profile($user)['permissions'] !== [];
    }

    public function isConfiguredAdministrator(User $user): bool
    {
        $email = mb_strtolower(trim($user->email));

        return in_array($email, config('services.hospeda.owner_admin_emails', []), true)
            || in_array($email, config('services.hospeda.owner_reviewer_emails', []), true);
    }

    public function requiresVerification(User $user): bool
    {
        return $this->isConfiguredAdministrator($user) || $this->isAdministrative($user);
    }

    private function challengeKey(User $user): string
    {
        return 'hospeda-admin-email-challenge:'.hash('sha256', mb_strtolower($user->getAuthIdentifier()));
    }
}
