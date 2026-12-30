<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The two-tone icons of the sidebar's destinations. Each is a file in
 * `resources/svg`, drawn in the color of the text around it, over a tint of
 * the logo's green that the theme gives the part marked `dos-icon-tint`.
 */
enum DuotoneIcon: string
{
    case ChartBar = 'dos-chart-bar';
    case FlagPennant = 'dos-flag-pennant';
    case GearSix = 'dos-gear-six';
    case HandHeart = 'dos-hand-heart';
    case House = 'dos-house';
    case Plugs = 'dos-plugs';
    case UsersThree = 'dos-users-three';
}
