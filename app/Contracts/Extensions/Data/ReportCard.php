<?php

declare(strict_types=1);

namespace App\Contracts\Extensions\Data;

use App\Enums\Ability;
use BackedEnum;

/**
 * A card an extension adds to Views & Reports. Everyone who sees it can
 * open Views & Reports, and holds the abilities the card names.
 */
final readonly class ReportCard
{
    /**
     * @param  string  $key  Names the card among the extension's own. Lowercase letters, digits, and hyphens.
     * @param  string  $title  The name of the view, as the core's are named: "Open pledges".
     * @param  string  $description  One sentence on what it lists.
     * @param  string  $url  Where the card leads: a page the extension adds.
     * @param  string|BackedEnum|null  $icon  A Heroicon, or the name of one. Null shows the icon of a table.
     * @param  Ability|null  $ability  An ability of the core a person must hold to see the card.
     * @param  string|null  $extensionAbility  An ability the extension declares, which a person must hold as well.
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $description,
        public string $url,
        public string|BackedEnum|null $icon = null,
        public ?Ability $ability = null,
        public ?string $extensionAbility = null,
    ) {}
}
