<?php

declare(strict_types=1);

return [

    /*
     * Extensions are installed with the application and do nothing until
     * they are named here. DONOROS_ENABLED_EXTENSIONS holds the slugs to
     * enable, separated by commas.
     */
    'extensions' => [
        'enabled' => array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) env('DONOROS_ENABLED_EXTENSIONS', '')),
        ), fn (string $slug): bool => $slug !== '')),
    ],

    /*
     * The gateway the giving pages hand a donor to, by the name it is
     * registered under. Stripe is the one the core provides.
     */
    'payments' => [
        'gateway' => env('DONOROS_PAYMENT_GATEWAY', 'stripe'),
    ],

];
