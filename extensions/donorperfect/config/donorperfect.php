<?php

declare(strict_types=1);

/*
 * How DonorOS reads DonorPerfect: over its API, or from the files it
 * exports. The key is read from the environment, never from the database.
 * Set these in .env, or with Docker Compose in the optional .env.extensions
 * file.
 */

return [
    /*
     * The key DonorPerfect gives for its XML API, as it gave it. The key
     * could change any record, and DonorOS only reads with it.
     */
    'api_key' => env('EXT_DONORPERFECT_API_KEY'),

    /*
     * A folder of CSV files exported from DonorPerfect. When it is set the
     * files are read, and the API is not asked.
     */
    'export_path' => env('EXT_DONORPERFECT_EXPORT_PATH'),

    /*
     * Where DonorPerfect's API answers.
     */
    'api_url' => env('EXT_DONORPERFECT_API_URL', 'https://www.donorperfect.net/prod/xmlrequest.asp'),

    /*
     * How many records are read at a time. The API gives at most 500 to a
     * request.
     */
    'page_size' => 250,

    /*
     * Seconds to wait for DonorPerfect to answer, and to connect.
     */
    'timeout' => 45,

    'connect_timeout' => 10,
];
