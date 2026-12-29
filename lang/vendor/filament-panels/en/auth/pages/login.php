<?php

declare(strict_types=1);

/*
 * DonorOS's own words for the second step of signing in, and for someone
 * who has tried too often. A line that is not here keeps Filament's.
 */

return [

    'multi_factor' => [
        'heading' => 'One more step',
        'subheading' => 'Enter your code to finish signing in.',
    ],

    'notifications' => [
        'throttled' => [
            'title' => 'Too many tries',
            'body' => 'For the safety of this account, wait :minutes min and try again.',
        ],
    ],

];
