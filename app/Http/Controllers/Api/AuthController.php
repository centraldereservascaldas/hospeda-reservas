<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\LoginAccountRequest;
use App\Http\Requests\RegisterAccountRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Models\User;
use App\Notifications\WelcomeAccountNotification;
use App\Services\AdminEmailChallenge;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuthController extends Controller
{
    public function register(RegisterAccountRequest $request): JsonResponse
    {
        $data = $request->validated();
        $name = trim($data['name']);
        if (count(preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: []) < 2) {
            return response()->json(['message' => 'Os dados informados são inválidos.', 'errors' => ['name' => ['Informe seu nome completo.']]], 422);
        }

        $email = mb_strtolower(trim($data['email']));
        if (User::query()->where('email', $email)->exists()) {
            Log::info('auth.register.duplicate_email', [
                'event' => 'auth.register.duplicate_email',
                'email_hash' => hash('sha256', $email),
                'ip' => $request->ip(),
            ]);

            return $this->registrationAcceptedResponse();
        }

        try {
            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => $data['password'],
            ]);
        } catch (UniqueConstraintViolationException) {
            Log::info('auth.register.duplicate_email', [
                'event' => 'auth.register.duplicate_email',
                'email_hash' => hash('sha256', $email),
                'ip' => $request->ip(),
            ]);

            return $this->registrationAcceptedResponse();
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            report($exception);
            $user->delete();

            return response()->json(['success' => false, 'code' => 'email_unavailable', 'message' => 'Não foi possível enviar a confirmação agora. Tente novamente.'], 503);
        }

        return $this->registrationAcceptedResponse();
    }

    public function login(LoginAccountRequest $request, AdminEmailChallenge $adminEmailChallenge): JsonResponse
    {
        $email = mb_strtolower(trim($request->validated('email')));
        $key = 'account-login:'.Str::transliterate($email).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            Log::warning('auth.login.throttled', [
                'event' => 'auth.login.throttled',
                'email_hash' => hash('sha256', $email),
                'ip' => $request->ip(),
            ]);

            return response()->json(['success' => false, 'code' => 'login_throttled', 'message' => 'Muitas tentativas. Aguarde e tente novamente.'], 429);
        }
        if (! Auth::attempt(['email' => $email, 'password' => $request->validated('password')], $request->boolean('remember'))) {
            RateLimiter::hit($key, 60);
            Log::warning('auth.login.failed', [
                'event' => 'auth.login.failed',
                'reason' => 'invalid_credentials',
                'email_hash' => hash('sha256', $email),
                'ip' => $request->ip(),
            ]);

            return response()->json(['success' => false, 'code' => 'invalid_credentials', 'message' => 'E-mail ou senha incorretos. Confira os dados e tente novamente.'], 422);
        }

        $user = $request->user();
        if (! $user->hasValidIdentityUuid()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['success' => false, 'code' => 'identity_migration_required', 'message' => 'A conta precisa ser vinculada aos dados existentes antes de acessar o sistema. Entre em contato com o suporte.'], 409);
        }
        if (! $user->hasVerifiedEmail()) {
            Log::warning('auth.login.blocked', [
                'event' => 'auth.login.blocked',
                'reason' => 'email_not_confirmed',
                'user_id' => $user->identity_uuid,
                'ip' => $request->ip(),
            ]);
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['success' => false, 'code' => 'email_not_confirmed', 'message' => 'Confirme seu e-mail pelo link que enviamos antes de entrar.'], 403);
        }

        if ($adminEmailChallenge->isAdministrative($user)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $request->session()->put('hospeda_admin_pending_user_id', $user->getAuthIdentifier());
            $request->session()->put('hospeda_admin_pending_token', bin2hex(random_bytes(32)));
            $request->session()->regenerate();
            try {
                $adminEmailChallenge->start($user, (string) $request->session()->get('hospeda_admin_pending_token'));
            } catch (Throwable $exception) {
                report($exception);
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['success' => false, 'code' => 'admin_email_unavailable', 'message' => 'Não foi possível enviar o código de acesso. Tente novamente.'], 503)
                    ->header('Cache-Control', 'no-store, private');
            }

            return response()->json([
                'success' => true,
                'requiresEmailVerification' => true,
                'message' => 'Se esta conta puder acessar o painel, enviaremos um código ao e-mail cadastrado.',
            ])->header('Cache-Control', 'no-store, private');
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        return response()->json(['success' => true, 'user' => $this->userPayload($user)])->header('Cache-Control', 'no-store, private');
    }

    public function verifyAdminEmail(Request $request, AdminEmailChallenge $challenge): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'regex:/^\d{6}$/']]);
        $user = $this->pendingAdmin($request);
        if (! $user instanceof User || ! $challenge->isAdministrative($user)
            || ! $challenge->verify($user, (string) $request->session()->get('hospeda_admin_pending_token'), $data['code'])) {
            Log::warning('auth.admin_2fa.failed', [
                'event' => 'auth.admin_2fa.failed',
                'user_id' => $user instanceof User ? $user->identity_uuid : null,
                'ip' => $request->ip(),
            ]);

            return response()->json(['success' => false, 'code' => 'admin_email_code_invalid', 'message' => 'O código está incorreto ou expirou. Solicite outro código.'], 422)
                ->header('Cache-Control', 'no-store, private');
        }

        $request->session()->forget('hospeda_admin_pending_user_id');
        $request->session()->forget('hospeda_admin_pending_token');
        Auth::login($user, false);
        $request->session()->regenerate();
        $request->session()->put('hospeda_admin_email_verified_until', now()->addHours(12)->timestamp);
        RateLimiter::clear('account-login:'.Str::transliterate(mb_strtolower($user->email)).'|'.$request->ip());

        return response()->json(['success' => true, 'user' => $this->userPayload($user)])->header('Cache-Control', 'no-store, private');
    }

    public function resendAdminEmail(Request $request, AdminEmailChallenge $challenge): JsonResponse
    {
        $user = $this->pendingAdmin($request);
        if (! $user instanceof User || ! $challenge->requiresVerification($user)) {
            return response()->json(['success' => true, 'message' => 'Se esta conta puder acessar o painel, enviaremos um novo código.'])
                ->header('Cache-Control', 'no-store, private');
        }

        try {
            $challenge->start($user, (string) $request->session()->get('hospeda_admin_pending_token'));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['success' => false, 'code' => 'admin_email_unavailable', 'message' => 'Não foi possível enviar o código. Tente novamente.'], 503)
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->json(['success' => true, 'message' => 'Se esta conta puder acessar o painel, enviaremos um novo código.'])
            ->header('Cache-Control', 'no-store, private');
    }

    public function current(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['success' => false, 'code' => 'authentication_required'], 401);
        }
        if (! $user->hasValidIdentityUuid()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['success' => false, 'code' => 'identity_migration_required', 'message' => 'A conta precisa ser vinculada aos dados existentes antes de acessar o sistema. Entre em contato com o suporte.'], 409);
        }

        return response()->json(['success' => true, 'user' => $this->userPayload($user)])->header('Cache-Control', 'no-store, private');
    }

    public function csrf(Request $request): JsonResponse
    {
        $request->session()->start();

        return response()->json(['success' => true]);
    }

    public function logout(Request $request, AdminEmailChallenge $challenge): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            $user = $this->pendingAdmin($request);
        }
        if ($user instanceof User) {
            $challenge->clear($user);
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['success' => true]);
    }

    private function pendingAdmin(Request $request): ?User
    {
        $identifier = $request->session()->get('hospeda_admin_pending_user_id');
        if (! is_string($identifier) && ! is_int($identifier)) {
            return null;
        }

        $user = User::query()->find($identifier);

        return $user instanceof User && $user->hasValidIdentityUuid() && $user->hasVerifiedEmail()
            ? $user
            : null;
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json(['success' => true, 'message' => 'Se a conta ainda precisar de confirmação, enviaremos um novo link.']);
    }

    public function requestVerification(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->validated('email');
        $key = 'verification-email:'.hash('sha256', $email);

        if (! RateLimiter::tooManyAttempts($key, 3)) {
            RateLimiter::hit($key, 3600);
            try {
                $user = User::query()->where('email', $email)->first();
                if ($user && ! $user->hasVerifiedEmail()) {
                    $user->sendEmailVerificationNotification();
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return response()->json(['success' => true, 'message' => 'Se a conta precisar de confirmação, enviaremos um novo link.']);
    }

    public function verify(string $id, string $hash): Response
    {
        $user = User::query()->where('identity_uuid', $id)->firstOrFail();
        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            abort(403);
        }
        if ($user->hasVerifiedEmail()) {
            return redirect()->away(rtrim((string) config('app.url'), '/').'/auth/email-confirmacao?status=success');
        }

        $user->markEmailAsVerified();
        event(new Verified($user));
        $user->notify(new WelcomeAccountNotification);

        return redirect()->away(rtrim((string) config('app.url'), '/').'/auth/email-confirmacao?status=success');
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        try {
            Password::sendResetLink(['email' => mb_strtolower(trim($request->validated('email')))]);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $this->passwordResetResponse();
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['password_confirmation'] = $request->input('password_confirmation');
        $email = mb_strtolower(trim($data['email']));
        $status = Password::reset(
            ['email' => $email, 'password' => $data['password'], 'password_confirmation' => $data['password_confirmation'], 'token' => $data['token']],
            function (User $user, string $password): void {
                $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
                if (config('session.driver') === 'database') {
                    app(DatabaseManager::class)
                        ->connection(config('session.connection'))
                        ->table(config('session.table'))
                        ->where('user_id', $user->getAuthIdentifier())
                        ->delete();
                }
            },
        );
        if ($status !== Password::PASSWORD_RESET) {
            Log::warning('auth.password_reset.failed', [
                'event' => 'auth.password_reset.failed',
                'email_hash' => hash('sha256', $email),
                'ip' => $request->ip(),
            ]);

            return response()->json(['success' => false, 'code' => 'password_reset_invalid', 'message' => 'Este link expirou ou já foi usado. Solicite um novo e-mail de recuperação.'], 422);
        }

        Log::info('auth.password_reset.succeeded', [
            'event' => 'auth.password_reset.succeeded',
            'email_hash' => hash('sha256', $email),
            'ip' => $request->ip(),
        ]);

        return response()->json(['success' => true, 'message' => 'Senha alterada com sucesso. Entre novamente na sua conta.']);
    }

    /** @return array{id: string, email: string, name: string, email_verified_at: ?string, phone: null, user_metadata: array{full_name: string}} */
    private function userPayload(User $user): array
    {
        return [
            'id' => (string) $user->identity_uuid,
            'email' => (string) $user->email,
            'name' => (string) $user->name,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'phone' => null,
            'user_metadata' => ['full_name' => (string) $user->name],
        ];
    }

    private function registrationAcceptedResponse(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Se este e-mail ainda não estiver cadastrado, enviaremos um link de confirmação.',
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    private function passwordResetResponse(): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Se houver uma conta com esse e-mail, enviaremos um link para redefinir a senha.']);
    }
}
