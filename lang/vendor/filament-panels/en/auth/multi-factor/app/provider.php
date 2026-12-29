<?php

declare(strict_types=1);

/*
 * DonorOS's own words for the authenticator app on Sign-in security and on
 * the sign-in page. A line that is not here keeps Filament's.
 */

return [

    'management_schema' => [
        'actions' => [
            'below_content' => 'An app on your phone shows a new six-digit code every half minute. It needs no signal and no email.',
            'messages' => [
                'enabled' => 'On',
                'disabled' => 'Off',
            ],
        ],
    ],

    'login_form' => [
        'code' => [
            'messages' => [
                'invalid' => 'That code did not match. Enter the one your app shows now.',
            ],
        ],
        'recovery_code' => [
            'messages' => [
                'invalid' => 'That recovery code did not match, or has been used.',
            ],
        ],
    ],

];
