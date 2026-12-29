<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

use App\Contracts\Extensions\Data\ExtensionAbility;

/**
 * An extension with abilities of its own: something a person may be
 * allowed to do in what the extension adds, which no ability of the core
 * describes.
 *
 * Each is held by the roles the extension names and by Admin, as a role of
 * the core is a fixed list of abilities. It is checked under its name like
 * any other: with `$user->can()`, a Filament action's `authorize()`, or the
 * `RequiresExtensionAbility` concern of a page. While the extension is
 * turned off, or set aside, nobody holds it.
 */
interface DeclaresAbilities
{
    /**
     * @return list<ExtensionAbility>
     */
    public function abilities(): array;
}
