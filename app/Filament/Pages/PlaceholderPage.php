<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use Filament\Pages\Page;

/**
 * A sidebar destination whose feature has not been built yet.
 */
abstract class PlaceholderPage extends Page
{
    protected string $view = 'filament.pages.placeholder';

    /**
     * One sentence describing what this area of the workspace will hold.
     */
    abstract protected function description(): string;

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'description' => $this->description(),
            'icon' => static::getNavigationIcon(),
        ];
    }
}
