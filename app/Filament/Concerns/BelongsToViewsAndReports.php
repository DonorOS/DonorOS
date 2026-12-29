<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Pages\ViewsAndReports;
use Illuminate\Contracts\Support\Htmlable;

/**
 * For a view or report an extension adds. The page is reached from its
 * card on Views & Reports, which `ContributesToReports` adds, and not from
 * the sidebar, and its breadcrumbs lead back there.
 *
 * Give the page a slug under `reports/`, which keeps Views & Reports
 * selected in the sidebar while it is open, and say who may open it with
 * `RequiresAbility` or `RequiresExtensionAbility`.
 */
trait BelongsToViewsAndReports
{
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        $title = $this->getTitle();

        return [
            ViewsAndReports::getUrl() => 'Views & Reports',
            '#' => $title instanceof Htmlable ? strip_tags($title->toHtml()) : $title,
        ];
    }
}
