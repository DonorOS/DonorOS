<?php

declare(strict_types=1);

/*
 * DonorOS's own words for a code by email on Sign-in security and on the
 * sign-in page. A line that is not here keeps Filament's.
 */

return [

    'management_schema' => [
        'actions' => [
            'label' => 'Code by email',
            'below_content' => 'DonorOS emails a six-digit code to the address you sign in with.',
            'messages' => [
                'enabled' => 'On',
                'disabled' => 'Off',
            ],
        ],
    ],

    'login_form' => [
        'code' => [
            'messages' => [
                'invalid' => 'That code did not match. Enter the newest one we sent.',
            ],
        ],
    ],

];
