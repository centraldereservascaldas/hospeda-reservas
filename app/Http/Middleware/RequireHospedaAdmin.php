<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\HospedaAdminAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class RequireHospedaAdmin
{
    public function __construct(private readonly HospedaAdminAccess $access) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $request->attributes->has('verified_guest')) {
            return response()->json(['message' => 'Entre com uma conta verificada.'], 401)->header('Cache-Control', 'private, no-store');
        }

        $profile = $this->access->profile($user);
        if ($profile['permissions'] === [] || ($permission !== null && ! in_array($permission, $profile['permissions'], true))) {
            Log::warning('authz.hospeda_admin.forbidden', [
                'event' => 'authz.hospeda_admin.forbidden',
                'permission' => $permission,
                'user_id' => $user->identity_uuid,
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Seu perfil não tem acesso a esta área.'], 403)->header('Cache-Control', 'private, no-store');
        }

        $request->attributes->set('hospeda_admin_profile', $profile);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
