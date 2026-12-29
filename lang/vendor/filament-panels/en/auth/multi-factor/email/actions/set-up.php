<?php

declare(strict_types=1);

/*
 * DonorOS's own words for setting up a code by email. A line that is not
 * here keeps Filament's.
 */

return [

    'modal' => [

        'heading' => 'Set up a code by email',

        'description' => 'We have just emailed you a six-digit code. Enter it to finish. From now on, DonorOS emails you a code each time you sign in.',

        'form' => [
            'code' => [
                'messages' => [
                    'invalid' => 'That code did not match. Enter the newest one we sent.',
                ],
            ],
        ],

        'actions' => [
            'submit' => [
                'label' => 'Turn on',
            ],
        ],

    ],

    'notifications' => [
        'enabled' => [
            'title' => 'Two-step sign-in is on',
        ],
    ],

];
