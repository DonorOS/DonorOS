<?php

declare(strict_types=1);

/*
 * How DonorOS reaches Virtuous. The key is read from the environment, never
 * from the database. Set it in .env, or with Docker Compose in the optional
 * .env.extensions file.
 */

return [
    /*
     * An API key made in Virtuous under Settings, Connectivity, API Keys. It
     * needs to read contacts, gifts, projects, campaigns, segments, and
     * notes. DonorOS never asks it to change anything.
     */
    'api_key' => env('EXT_VIRTUOUS_API_KEY'),

    'api_url' => env('EXT_VIRTUOUS_API_URL', 'https://api.virtuoussoftware.com'),

    /*
     * How many records each request asks for. Virtuous gives at most 1,000.
     */
    'page_size' => 500,

    /*
     * Seconds to wait for Virtuous to answer, and to connect.
     */
    'timeout' => 30,

    'connect_timeout' => 10,
];
