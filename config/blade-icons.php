<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Icon Sets
    |--------------------------------------------------------------------------
    |
    | The two-tone icons of the sidebar, which DonorOS serves itself. A file
    | in resources/svg is named by its prefix and its own name: house.svg is
    | "dos-house". App\Enums\DuotoneIcon lists them. Every other icon comes
    | from Heroicons, which registers its own set.
    |
    */

    'sets' => [

        'donoros' => [
            'path' => 'resources/svg',
            'prefix' => 'dos',
        ],

    ],

];
