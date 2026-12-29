<?php

declare(strict_types=1);

/*
 * DonorOS's own words for setting up an authenticator app. A line that is
 * not here keeps Filament's.
 */

return [

    'modal' => [

        'description' => 'Use any authenticator app on your phone. Many password managers have one built in.',

        'content' => [
            'recovery_codes' => [
                'instruction' => 'Keep these recovery codes somewhere safe, such as a password manager or a printed page. Each one signs you in once if you lose your phone. They are shown only now:',
            ],
        ],

        'form' => [
            'code' => [
                'below_content' => 'From now on, DonorOS asks for a code from this app each time you sign in.',
                'messages' => [
                    'invalid' => 'That code did not match. Enter the one your app shows now.',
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
