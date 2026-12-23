<?php

declare(strict_types=1);

/*
 * How DonorOS reaches Neon CRM. The organization ID and the key are read
 * from the environment, never from the database. Set them in .env, or with
 * Docker Compose in the optional .env.extensions file.
 */

return [
    /*
     * The organization ID, from the organization's profile in Neon CRM.
     */
    'org_id' => env('EXT_NEON_CRM_ORG_ID'),

    /*
     * The API key of a user in Neon CRM. The key may do what its user may, so
     * give it a user of its own that can only read.
     */
    'api_key' => env('EXT_NEON_CRM_API_KEY'),

    /*
     * Where Neon CRM's API answers. A trial account's is
     * https://trial.neoncrm.com/v2.
     */
    'api_url' => env('EXT_NEON_CRM_API_URL', 'https://api.neoncrm.com/v2'),

    /*
     * How many requests are made to one of Neon CRM's endpoints at once. It
     * allows five, shared with anything else that uses the API.
     */
    'at_once' => 3,

    /*
     * How many records each list is asked for at a time.
     */
    'page_size' => 200,

    /*
     * Seconds after which a page is handed over with what has been read, and
     * reading carries on in the next.
     */
    'seconds_per_page' => 12,

    /*
     * Seconds to wait for Neon CRM to answer, and to connect.
     */
    'timeout' => 30,

    'connect_timeout' => 10,
];
