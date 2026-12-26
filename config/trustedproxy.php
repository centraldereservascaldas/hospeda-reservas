<?php

$trustedProxies = trim((string) env('TRUSTED_PROXIES', ''));

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Configure the reverse proxy IP addresses or CIDR ranges (comma-separated)
    | that terminate TLS in front of this container (e.g. Coolify/Traefik).
    | Leave empty in local development when connecting directly.
    |
    */

    'proxies' => $trustedProxies === '' ? null : $trustedProxies,
];
