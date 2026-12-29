<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Contracts\Extensions\Data\ExtensionAbility;
use App\Contracts\Extensions\DeclaresKind;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\Ability;
use App\Enums\ExtensionKind;
use App\Enums\UserRole;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\RequiresAbility;
use App\Services\Extensions\ExtensionAbilities;
use App\Services\Extensions\ExtensionCompatibility;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Filament\Pages\Page;

/**
 * The extensions installed with DonorOS, and which of them are turned on.
 * The page changes nothing: an extension is installed with the application
 * and enabled in its environment.
 *
 * Payment gateways and migration sources are listed apart from the rest,
 * each under a heading of its own, so that a source an organization uses
 * once to move its records is not taken for a lasting connection.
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
     *     groups: list<array{kind: string|null, heading: string|null, extensions: list<array{slug: string, name: string, version: string, description: string, enabled: bool, problem: string|null, incompatible: bool, settingsUrl: string|null, abilities: list<array{label: string, roles: string}>}>}>,
     *     importsUrl: string|null,
     *     missing: list<string>,
     *     unloaded: array<string, string>,
     *     version: string,
     * }
     */
    protected function getViewData(): array
    {
        $registry = app(ExtensionRegistry::class);
        $problems = app(ExtensionProblems::class);

        /** @var array<string, list<array{slug: string, name: string, version: string, description: string, enabled: bool, problem: string|null, incompatible: bool, settingsUrl: string|null, abilities: list<array{label: string, roles: string}>}>> $byKind */
        $byKind = [];

        $abilities = app(ExtensionAbilities::class)->byExtension();

        foreach ($registry->all() as $extension) {
            $slug = $extension->slug();
            $enabled = $registry->isEnabled($slug);

            // Asked for last, so that an address that cannot be worked out sets the extension aside.
            $settingsUrl = $enabled ? $problems->attempt($slug, fn (): ?string => $extension->settingsUrl()) : null;

            $kind = self::kindOf($extension);

            $byKind[$kind === null ? '' : $kind->value][] = [
                'slug' => $slug,
                'name' => $extension->name(),
                'version' => $extension->version(),
                'description' => $extension->description(),
                'enabled' => $registry->isEnabled($slug),
                'problem' => $problems->failures()[$slug] ?? $problems->incompatibilities()[$slug] ?? null,
                'incompatible' => isset($problems->incompatibilities()[$slug]),
                'settingsUrl' => $settingsUrl,
                'abilities' => array_map(fn (ExtensionAbility $ability): array => [
                    'label' => $ability->label,
                    'roles' => implode(', ', array_map(
                        fn (UserRole $role): string => $role->getLabel(),
                        ExtensionAbilities::rolesHolding($ability),
                    )),
                ], $abilities[$slug] ?? []),
            ];
        }

        return [
            'groups' => self::groups($byKind),
            'importsUrl' => Imports::canAccess() ? Imports::getUrl() : null,
            'missing' => $registry->missing(),
            'unloaded' => $problems->unloaded(),
            'version' => app(ExtensionCompatibility::class)->version(),
        ];
    }

    private static function kindOf(DonorOSExtension $extension): ?ExtensionKind
    {
        return $extension instanceof DeclaresKind ? $extension->kind() : null;
    }

    /**
     * The extensions that add to the workspace first, then each kind. A kind
     * is always under its heading, which says what it is for. The rest are
     * under one only when a kind is listed beside them.
     *
     * @template TExtension
     *
     * @param  array<string, list<TExtension>>  $byKind  The extensions by their kind's value, and by '' for the rest.
     * @return list<array{kind: string|null, heading: string|null, extensions: list<TExtension>}>
     */
    private static function groups(array $byKind): array
    {
        $groups = [];

        if (isset($byKind[''])) {
            $groups[] = ['kind' => null, 'heading' => count($byKind) > 1 ? 'Features' : null, 'extensions' => $byKind['']];
        }

        foreach (ExtensionKind::cases() as $kind) {
            if (isset($byKind[$kind->value])) {
                $groups[] = [
                    'kind' => $kind->value,
                    'heading' => match ($kind) {
                        ExtensionKind::PaymentGateway => 'Payment gateways',
                        ExtensionKind::MigrationSource => 'Migration sources',
                    },
                    'extensions' => $byKind[$kind->value],
                ];
            }
        }

        return $groups;
    }
}
