<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Behind a reverse proxy that terminates HTTPS (Caddy, nginx, a load
    | balancer), list its addresses so X-Forwarded-Proto/For/Host are honored:
    | otherwise generated URLs and redirects use http://, assets are blocked
    | as mixed content, the SSO redirect URI does not match and every request
    | appears to come from the proxy's IP (shared login throttling, audit IPs).
    | Comma-separated IPs/CIDRs, or "*" to trust the calling address. Only
    | trust what cannot be reached directly from the internet.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
