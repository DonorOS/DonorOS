<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a connection between two people is. A parent and child, and an
 * introduction, have a direction: the parent, and whoever made the
 * introduction, come first. The others read the same from both sides.
 *
 * There is no type for a couple. Spouses share a household, which is what
 * names and addresses them together.
 */
enum ConnectionType: string
{
    case ParentChild = 'parent_child';
    case Sibling = 'sibling';
    case Family = 'family';
    case Friend = 'friend';
    case Introduction = 'introduction';
}
