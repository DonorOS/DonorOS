<?php

declare(strict_types=1);

/*
 * How DonorOS reaches Salesforce. The client ID and secret are read from
 * the environment, never from the database. Set them in .env, or with
 * Docker Compose in the optional .env.extensions file.
 */

return [
    /*
     * The organization's own Salesforce address, under Setup, My Domain,
     * such as https://your-organization.my.salesforce.com.
     */
    'url' => env('EXT_SALESFORCE_URL'),

    /*
     * The consumer key and secret of an app in Salesforce that has the
     * client credentials flow turned on. What DonorOS may read is what the
     * user the app runs as may read.
     */
    'client_id' => env('EXT_SALESFORCE_CLIENT_ID'),

    'client_secret' => env('EXT_SALESFORCE_CLIENT_SECRET'),

    /*
     * The version of Salesforce's API to ask.
     */
    'api_version' => env('EXT_SALESFORCE_API_VERSION', 'v62.0'),

    /*
     * The contact roles that give a soft credit, separated by commas. Use
     * the ones chosen in NPSP Settings.
     */
    'soft_credit_roles' => env('EXT_SALESFORCE_SOFT_CREDIT_ROLES', 'Soft Credit, Matched Donor'),

    /*
     * How many records each page reads. The records of a page's donations
     * are asked for by their IDs, in the address of a request, so no page
     * holds more than 200.
     */
    'page_size' => 200,

    /*
     * Seconds to wait for Salesforce to answer, and to connect.
     */
    'timeout' => 30,

    'connect_timeout' => 10,
];
