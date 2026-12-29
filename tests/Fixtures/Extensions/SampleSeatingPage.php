<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Filament\Concerns\RequiresExtensionAbility;
use Filament\Pages\Page;

/**
 * A page of an extension, open to those who hold one of its abilities.
 */
final class SampleSeatingPage extends Page
{
    use RequiresExtensionAbility;

    protected static function extensionAbility(): string
    {
        return SampleExtension::SEATING;
    }
}
