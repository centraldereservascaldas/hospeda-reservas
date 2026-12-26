<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AdminEmailChallenge;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class RequireAdminEmailVerification
{
    public function __construct(private readonly AdminEmailChallenge $challenge) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $this->challenge->requiresVerification($user)) {
            return $next($request);
        }
        $verifiedUntil = (int) $request->session()->get('hospeda_admin_email_verified_until', 0);
        if ($verifiedUntil <= now()->timestamp) {
            Log::warning('authz.admin_2fa.required', [
                'event' => 'authz.admin_2fa.required',
                'user_id' => $user->identity_uuid,
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return response()->json(['success' => false, 'code' => 'admin_email_verification_required', 'message' => 'Confirme o código enviado ao e-mail da equipe.'], 403)
                ->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
