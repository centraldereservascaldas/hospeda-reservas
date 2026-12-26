<?php

use App\Http\Middleware\RedirectCanonicalHost;
use App\Http\Middleware\RequireExistingReservationOwner;
use App\Http\Middleware\RequireHospedaAdmin;
use App\Http\Middleware\RequireOwnerAdmin;
use App\Http\Middleware\RequireVerifiedAccount;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->append(RedirectCanonicalHost::class);
        $middleware->preventRequestForgery(except: ['webhook/mercado-pago-crcn']);
        $middleware->alias([
            'account.verified' => RequireVerifiedAccount::class,
            'existing-reservation.owner' => RequireExistingReservationOwner::class,
            'owner.admin' => RequireOwnerAdmin::class,
            'hospeda.admin' => RequireHospedaAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (InvalidSignatureException $exception, Request $request) {
            if ($request->is('api/auth/verify-email/*') && ! $request->expectsJson()) {
                return redirect()->away(rtrim((string) config('app.url'), '/').'/auth/email-confirmacao?status=invalid');
            }
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
