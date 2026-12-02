<?php

namespace App\Http\Middleware;

use App\Services\AffiliateAttributionService;
use App\Services\AffiliateDestinationUrl;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CaptureAffiliateCode
{
    public function __construct(private readonly AffiliateAttributionService $attribution) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $code = $request->query->all()['affiliate_code'] ?? null;
        $path = $request->getPathInfo();

        if ($request->method() !== 'GET' || (! $response->isSuccessful() && ! $response->isRedirect())
            || ! is_string($code) || ! preg_match('/\A[A-Za-z0-9]{24}\z/', $code)
            || AffiliateDestinationUrl::normalize($path) !== $path
            || $request->is('blog', 'blog/*')
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return $response;
        }

        $click = $this->attribution->recordClick($request, $code, $path);
        if ($click !== null) {
            $response->headers->setCookie($this->attribution->cookie($click['attributionId']));
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');
        }

        return $response;
    }
}
