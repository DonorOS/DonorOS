<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Hosts
    |--------------------------------------------------------------------------
    |
    | DonorOS answers only to the host name in APP_URL, and to the server's
    | own loopback names. A request under any other name is refused, so
    | that no link in an email can be made to carry a name a visitor sent.
    |
    | TRUSTED_HOSTS adds more: host names separated by commas, without a
    | scheme or a port, for an installation that is reached under more than
    | one name.
    |
    */

    'hosts' => array_values(array_filter(
        array_map(trim(...), explode(',', (string) env('TRUSTED_HOSTS', ''))),
        fn (string $host): bool => $host !== '',
    )),

];
