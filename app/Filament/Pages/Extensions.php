<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\Ability;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\RequiresAbility;
use App\Services\Extensions\ExtensionCompatibility;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Filament\Pages\Page;

/**
 * The extensions installed with DonorOS, and which of them are turned on.
 * The page changes nothing: an extension is installed with the application
 * and enabled in its environment.
 */
final class Extensions extends Page
{
    use HasSettingsSubNavigation;
    use RequiresAbility;

    /**
     * The sidebar group for a destination an extension adds, below the
     * core's own. A page or resource names it as its navigation group.
     */
    public const string NAVIGATION_GROUP = 'Extensions';

    protected static ?string $title = 'Extensions';

    protected static ?string $slug = 'settings/extensions';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.extensions';

    protected static function ability(): Ability
    {
        return Ability::ManageExtensions;
    }

    public function getSubheading(): string
    {
        return 'What is installed alongside DonorOS, and what is turned on.';
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            Settings::getUrl() => 'Settings',
            '#' => 'Extensions',
        ];
    }

    /**
     * The breadcrumbs of a page an extension adds beneath this one:
     * Settings, Extensions, and then the page's own trail.
     *
     * @param  array<string, string>  $trail  Each crumb's label by its address, with `#` for the page itself.
     * @return array<string, string>
     */
    public static function breadcrumbsTo(array $trail): array
    {
        return [
            Settings::getUrl() => 'Settings',
            self::getUrl() => 'Extensions',
            ...$trail,
        ];
    }

    /**
     * @return array{
     *     extensions: list<array{slug: string, name: string, version: string, description: string, enabled: bool, problem: string|null, incompatible: bool, settingsUrl: string|null}>,
     *     missing: list<string>,
     *     unloaded: array<string, string>,
     *     version: string,
     * }
     */
    protected function getViewData(): array
    {
        $registry = app(ExtensionRegistry::class);
        $problems = app(ExtensionProblems::class);

        $extensions = array_map(function (DonorOSExtension $extension) use ($registry, $problems): array {
            $slug = $extension->slug();
            $enabled = $registry->isEnabled($slug);

            // Asked for last, so that an address that cannot be worked out sets the extension aside.
            $settingsUrl = $enabled ? $problems->attempt($slug, fn (): ?string => $extension->settingsUrl()) : null;

            return [
                'slug' => $slug,
                'name' => $extension->name(),
                'version' => $extension->version(),
                'description' => $extension->description(),
                'enabled' => $registry->isEnabled($slug),
                'problem' => $problems->failures()[$slug] ?? $problems->incompatibilities()[$slug] ?? null,
                'incompatible' => isset($problems->incompatibilities()[$slug]),
                'settingsUrl' => $settingsUrl,
            ];
        }, $registry->all());

        return [
            'extensions' => $extensions,
            'missing' => $registry->missing(),
            'unloaded' => $problems->unloaded(),
            'version' => app(ExtensionCompatibility::class)->version(),
        ];
    }
}
