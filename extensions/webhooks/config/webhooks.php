<?php

declare(strict_types=1);

return [

    /*
     * Whether an endpoint's address must use https. Unset or empty, it must
     * in production and need not elsewhere.
     */
    'require_https' => env('DONOROS_WEBHOOKS_REQUIRE_HTTPS'),

    /*
     * Whether a request may go to a loopback or private address. Leave it
     * off unless the receiver runs on your own network. Link-local
     * addresses are refused either way.
     */
    'allow_private_network' => (bool) env('DONOROS_WEBHOOKS_ALLOW_PRIVATE_NETWORK', false),

    /*
     * How long one attempt may take, in seconds, and how long it may wait
     * to connect.
     */
    'timeout' => 10,
    'connect_timeout' => 5,

    /*
     * How many times a delivery is attempted before it is marked failed.
     * The wait after a failed attempt starts at `backoff_base` seconds and
     * grows five times each attempt, up to `backoff_max`.
     */
    'max_attempts' => 6,
    'backoff_base' => 60,
    'backoff_max' => 21_600,

    /*
     * How many days a delivery is kept in the log.
     */
    'retention_days' => 30,

];
