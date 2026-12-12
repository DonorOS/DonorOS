<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The reverse proxies and load balancers whose X-Forwarded-* headers are
    | believed. Behind one, they tell the application the visitor's address
    | and whether the request arrived over HTTPS. No proxy is trusted until
    | TRUSTED_PROXIES is set, so a client that sends these headers directly
    | is ignored.
    |
    | Give addresses or CIDR ranges separated by commas, or "*" to trust
    | whichever host connects. Use "*" only when the application cannot be
    | reached except through the proxy.
    |
    */

    'proxies' => env('TRUSTED_PROXIES') ?: null,

];
