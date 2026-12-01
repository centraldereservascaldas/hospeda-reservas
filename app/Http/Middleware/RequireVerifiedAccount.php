<?php

namespace App\Http\Middleware;

use App\Data\VerifiedGuest;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireVerifiedAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['success' => false, 'code' => 'authentication_required', 'message' => 'Entre na sua conta para continuar.'], 401);
        }
        if (! $user->hasValidIdentityUuid()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['success' => false, 'code' => 'identity_migration_required', 'message' => 'A conta precisa ser vinculada aos dados existentes antes de acessar o sistema. Entre em contato com o suporte.'], 409);
        }
        if (! $user->hasVerifiedEmail()) {
            return response()->json(['success' => false, 'code' => 'email_not_confirmed', 'message' => 'Confirme seu e-mail antes de continuar.'], 403);
        }

        $fullName = trim($user->name);
        if (count(preg_split('/\s+/', $fullName, -1, PREG_SPLIT_NO_EMPTY) ?: []) < 2) {
            return response()->json(['success' => false, 'code' => 'profile_name_required', 'message' => 'Atualize seu nome completo antes de reservar.'], 403);
        }

        $guest = new VerifiedGuest(
            id: (string) $user->identity_uuid,
            email: mb_strtolower(trim($user->email)),
            fullName: $fullName,
            user: [],
        );
        $request->attributes->set('verified_guest', $guest);

        return $next($request);
    }
}
