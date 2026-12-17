<?php

declare(strict_types=1);

/*
 * How DonorOS reaches Bloomerang. The key is read from the environment,
 * never from the database. Set it in .env, or with Docker Compose in the
 * optional .env.extensions file.
 */

return [
    /*
     * A private API key, made in Bloomerang by an administrator under Edit My
     * User. The key could change any record, and DonorOS only reads with it.
     */
    'api_key' => env('EXT_BLOOMERANG_API_KEY'),

    /*
     * Where Bloomerang's API answers, with its version.
     */
    'api_url' => env('EXT_BLOOMERANG_API_URL', 'https://api.bloomerang.co/v2'),

    /*
     * How many records each request asks for. Bloomerang gives at most 50.
     */
    'page_size' => 50,

    /*
     * Seconds to wait for Bloomerang to answer, and to connect.
     */
    'timeout' => 30,

    'connect_timeout' => 10,
];
