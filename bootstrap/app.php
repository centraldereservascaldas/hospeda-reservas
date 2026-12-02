<?php

use App\Http\Middleware\CaptureAffiliateCode;
use App\Http\Middleware\RedirectCanonicalHost;
use App\Http\Middleware\RequireExistingReservationOwner;
use App\Http\Middleware\RequireOwnerAdmin;
use App\Http\Middleware\RequireVerifiedAccount;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(RedirectCanonicalHost::class);
        $middleware->web(append: [CaptureAffiliateCode::class]);
        $middleware->alias([
            'account.verified' => RequireVerifiedAccount::class,
            'existing-reservation.owner' => RequireExistingReservationOwner::class,
            'owner.admin' => RequireOwnerAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
