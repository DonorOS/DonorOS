<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

use Filament\Widgets\Widget;

/**
 * An extension that adds widgets to the Home page. They are shown below
 * the core's own figures, and each decides who sees it with `canView()`.
 */
interface ContributesToHome
{
    /**
     * @return list<class-string<Widget>>
     */
    public function homeWidgets(): array;
}
