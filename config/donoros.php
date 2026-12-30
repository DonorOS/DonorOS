<?php

declare(strict_types=1);

return [

    /*
     * The DonorOS this is. A build between releases carries the version
     * it will be released as, marked -dev. An extension that names the
     * DonorOS it was built for is held to it.
     */
    'version' => '1.9.5-dev',

    /*
     * Extensions are installed with the application and do nothing until
     * they are named here. DONOROS_ENABLED_EXTENSIONS holds the slugs to
     * enable, separated by commas. Each extension has a directory of its
     * own under the path below, named for its slug.
     */
    'extensions' => [
        'path' => base_path('extensions'),
        'enabled' => array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) env('DONOROS_ENABLED_EXTENSIONS', '')),
        ), fn (string $slug): bool => $slug !== '')),
    ],

    /*
     * The PostgreSQL login the running application connects as, apart
     * from the owner that applies migrations. Only the container that
     * applies migrations is given these: `donoros:app-login` creates the
     * login from them. Unset, DonorOS connects as the owner throughout.
     */
    'database' => [
        'app_login' => [
            'username' => env('DB_APP_USERNAME'),
            'password' => env('DB_APP_PASSWORD'),
        ],
    ],

    /*
     * The gateway the giving pages hand a donor to, by the name it is
     * registered under. Stripe is the one the core provides, and the one
     * used while the setting is unset or empty.
     */
    'payments' => [
        'gateway' => env('DONOROS_PAYMENT_GATEWAY') ?: 'stripe',
    ],

    /*
     * The assistant inside the workspace: the AI provider it asks, by the
     * name it is registered under, and the model. The provider's key is in
     * config/services.php. The two prices are dollars for a million tokens
     * read and written, for a model whose price DonorOS does not know.
     */
    'assistant' => [
        'provider' => env('DONOROS_ASSISTANT_PROVIDER') ?: 'anthropic',
        'model' => env('DONOROS_ASSISTANT_MODEL'),
        'input_price' => env('DONOROS_ASSISTANT_INPUT_PRICE'),
        'output_price' => env('DONOROS_ASSISTANT_OUTPUT_PRICE'),
    ],

    /*
     * Demo mode runs DonorOS as a public sandbox on sample data: anyone
     * may sign in, nothing leaves the server, and the database is erased
     * and seeded again on a schedule. Never turn it on for an installation
     * that holds real records. Read it through App\Services\Demo\DemoMode.
     */
    'demo' => [
        'enabled' => filter_var(env('DONOROS_DEMO_MODE', false), FILTER_VALIDATE_BOOLEAN),
    ],

];
