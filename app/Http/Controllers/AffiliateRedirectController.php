<?php

namespace App\Http\Controllers;

use App\Services\AffiliateAttributionService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AffiliateRedirectController extends Controller
{
    public function __invoke(Request $request, string $token, AffiliateAttributionService $attribution): Response
    {
        $click = $attribution->recordClick($request, $token);
        if ($click === null) {
            abort(404);
        }

        $canonicalBaseUrl = rtrim((string) config('app.url'), '/');

        $destination = $click['destinationPath'] !== null
            ? $canonicalBaseUrl.$click['destinationPath']
            : $canonicalBaseUrl.'/apartamento/'.rawurlencode((string) $click['listingId']);

        return redirect()->to($destination, 302)
            ->withCookie($attribution->cookie($click['attributionId']))
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
