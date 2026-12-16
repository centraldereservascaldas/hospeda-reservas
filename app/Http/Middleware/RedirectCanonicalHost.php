<?php

namespace App\Http\Middleware;

use App\Services\LegacyPublicUrlResolver;
use App\Services\PublicPageRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class RedirectCanonicalHost
{
    public function __construct(private LegacyPublicUrlResolver $urls, private PublicPageRegistry $pages) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $adminHost = (string) config('services.hospeda.admin_host');
        if ($adminHost !== '' && strcasecmp($request->getHost(), $adminHost) === 0
            && in_array($request->method(), ['GET', 'HEAD'], true)) {
            if ($request->path() === '/') {
                return new RedirectResponse('/admin', 302, ['Cache-Control' => 'private, no-store']);
            }
            if (! $request->is('admin', 'admin/*', 'api', 'api/*', 'up')) {
                return redirect()->away(rtrim((string) config('app.url'), '/').$request->getRequestUri());
            }
        }

        $host = mb_strtolower($request->getHost());
        if (! in_array($host, config('legacy_redirects.hosts', []), true)) {
            return $next($request);
        }

        $canonical = $this->pages->origin();
        if ($canonical !== config('legacy_redirects.canonical_origin')) {
            return $this->unavailable();
        }
        $partnerPath = $this->urls->partnerPath($request->getPathInfo());
        if ($partnerPath !== null && in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $this->redirectTo($canonical, $partnerPath, $request, 302);
        }

        if (mb_strtolower((string) parse_url($canonical, PHP_URL_HOST)) === $host) {
            if (in_array($request->method(), ['GET', 'HEAD'], true)
                && preg_match('~^/apartamento/[a-f0-9]{24}(?:/[^/]+)?/?$~iD', $request->getPathInfo()) === 1) {
                $destination = $this->urls->destination($request->getPathInfo());
                if ($destination !== $request->getPathInfo()) {
                    return $this->redirectTo($canonical, $destination, $request);
                }
            }

            return $next($request);
        }

        $legacyDomain = in_array($host, config('legacy_redirects.legacy_domains', []), true);
        $path = $request->getPathInfo();
        if ($legacyDomain && $this->isOperational($path)) {
            return $this->operationalResponse($request);
        }
        if ($legacyDomain && ! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $this->unavailable();
        }

        if (! in_array($request->method(), ['GET', 'HEAD'], true)
            || $request->is('api', 'api/*', 'external', 'external/*', 'up')) {
            return $legacyDomain ? $this->unavailable() : $next($request);
        }

        if (in_array(rtrim($path, '/'), ['/pt/search', '/s/homes'], true)) {
            return $this->redirectTo($canonical, '/s/homes', $request, 302);
        }

        $resolve = $legacyDomain || in_array(rtrim($path, '/'), ['/pt', '/pt/contact', '/pt/terms-and-conditions', '/pt/politica-de-privacidade'], true)
            || str_starts_with($path, '/pt/building/') || str_starts_with($path, '/pt/apartment/')
            || str_starts_with($path, '/pt/apartments/') || str_starts_with($path, '/condominios/') || str_starts_with($path, '/apartamento/');
        $destination = $resolve ? $this->urls->destination($path) : $path;

        return $this->redirectTo($canonical, $destination, $request);
    }

    private function redirectTo(string $canonical, string $destination, Request $request, int $status = Response::HTTP_MOVED_PERMANENTLY): Response
    {
        $query = $this->rawQuery($request);

        return redirect()->to($canonical.$destination.($query !== null && $query !== '' ? (str_contains($destination, '?') ? '&' : '?').$query : ''), $status);
    }

    private function rawQuery(Request $request): ?string
    {
        $query = $request->server('QUERY_STRING');
        abort_if($query !== null && (! is_string($query) || preg_match('/[\r\n]/', $query) === 1), 400);

        return $query;
    }

    private function isOperational(string $path): bool
    {
        if (preg_match('~(?:^|/)(?:customerprofile|owner-statements)(?:/|$)~i', $path) === 1) {
            return true;
        }

        return preg_match('~^/(?:pt/)?(?:reservations?|reservation-find|paymentlink[^/]*|payment|pagamento|booking|checkout|reservar|customer|login|logout|auth|account|conta|favoritos|wishlist|admin|extranet|dashboard|sms|smsRoutes|reset|confirm|token|webhook|afiliados)(?:/|$)~i', $path) === 1;
    }

    private function operationalResponse(Request $request): Response
    {
        $origin = config('legacy_redirects.operational_origin');
        // Only the verified Stays tenant may receive operational URLs.
        $supportedPath = preg_match('~^/(?:pt/(?:reservation-find|paymentlink[^/]*)(?:/|$)|customer/pt/reservation(?:/|$))~i', $request->getPathInfo()) === 1;
        if ($origin !== 'https://crcn.stays.net' || ! $supportedPath) {
            return $this->unavailable();
        }

        $query = $this->rawQuery($request);
        $url = $origin.$request->getPathInfo().($query !== null && $query !== '' ? '?'.$query : '');

        return redirect($url, in_array($request->method(), ['GET', 'HEAD'], true) ? 302 : 307)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function unavailable(): Response
    {
        return response('Este serviço está temporariamente indisponível.', 503)
            ->header('Cache-Control', 'no-store, private')
            ->header('Retry-After', '300');
    }
}
