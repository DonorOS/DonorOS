<?php

declare(strict_types=1);

namespace App\Contracts\Extensions\Data;

use App\Enums\Ability;
use Livewire\Component;

/**
 * A card an extension adds to the side column of a constituent's profile.
 */
final readonly class ProfileSection
{
    /**
     * @param  string  $key  Names the section among the extension's own. Lowercase letters, digits, and hyphens.
     * @param  string  $heading  Shown above the card.
     * @param  class-string<Component>  $component  A Livewire component. It is mounted with the constituent's id as `constituentId`.
     * @param  Ability|null  $ability  Who sees the section. Null shows it to everyone who can open the profile.
     * @param  string|null  $extensionAbility  An ability the extension declares, which a person must hold as well to see the section.
     */
    public function __construct(
        public string $key,
        public string $heading,
        public string $component,
        public ?Ability $ability = null,
        public ?string $extensionAbility = null,
    ) {}
}
