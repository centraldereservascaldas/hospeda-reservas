<?php

namespace App\Services;

class AffiliateDestinationUrl
{
    public static function normalize(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\\\\]/', $value)) {
            return null;
        }

        $parts = parse_url($value);
        if (! is_array($parts)) {
            return null;
        }

        if (isset($parts['scheme']) || isset($parts['host'])) {
            $allowedHosts = array_filter([
                strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
                'centraldereservascaldas.com',
                'www.centraldereservascaldas.com',
            ]);
            if (! in_array(strtolower((string) ($parts['host'] ?? '')), $allowedHosts, true)
                || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass'])) {
                return null;
            }
        } elseif (! str_starts_with($value, '/') || str_starts_with($value, '//')) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '/');
        if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        $decodedPath = strtolower($path);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $decodedPath = rawurldecode($decodedPath);
        }
        if (str_starts_with($decodedPath, '//')
            || str_contains($decodedPath, '\\')
            || preg_match('#(^|/)\.\.?(/|$)#', $decodedPath)) {
            return null;
        }
        $blockedPrefixes = ['/a/', '/api/', '/auth/', '/owner/', '/affiliate/', '/admin/', '/external/', '/checkout/'];
        $blockedExact = ['/a', '/api', '/auth', '/owner', '/affiliate', '/admin', '/external', '/checkout'];
        if (in_array($decodedPath, $blockedExact, true)) {
            return null;
        }
        foreach ($blockedPrefixes as $prefix) {
            if (str_starts_with($decodedPath, $prefix)) {
                return null;
            }
        }

        $normalized = $path;
        if (isset($parts['query']) && $parts['query'] !== '') {
            $normalized .= '?'.$parts['query'];
        }

        return $normalized;
    }
}
