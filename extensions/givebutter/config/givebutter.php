<?php

declare(strict_types=1);

/*
 * How DonorOS reaches Givebutter. The key is read from the environment,
 * never from the database. Set it in .env, or with Docker Compose in the
 * optional .env.extensions file.
 */

return [
    /*
     * An API key, made in Givebutter under Settings, Integrations, API Keys.
     * The key could change records, and DonorOS only reads with it.
     */
    'api_key' => env('EXT_GIVEBUTTER_API_KEY'),

    /*
     * Where Givebutter's API answers, without its version.
     */
    'api_url' => env('EXT_GIVEBUTTER_API_URL', 'https://api.givebutter.com'),

    /*
     * How many records each request asks for. Givebutter gives at most 100.
     */
    'page_size' => 100,

    /*
     * How many requests one step makes where Givebutter has to be asked
     * about each contact, or each household, on its own. A step has to end
     * well within half a minute.
     */
    'requests_per_step' => 15,

    /*
     * Seconds to wait for Givebutter to answer, and to connect.
     */
    'timeout' => 30,

    'connect_timeout' => 10,
];
