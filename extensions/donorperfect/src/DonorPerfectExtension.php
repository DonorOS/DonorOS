<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect;

use App\Contracts\Extensions\DeclaresKind;
use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Enums\ExtensionKind;
use Filament\Contracts\Plugin;

/**
 * DonorPerfect: a source an organization migrates from. It adds no page to
 * the workspace. Its connection is shown with the other sources, under
 * Settings, Imports.
 */
final class DonorPerfectExtension implements DeclaresKind, DonorOSExtension
{
    public const string SLUG = 'donorperfect';

    public const string VERSION = '0.1.0';

    public function kind(): ExtensionKind
    {
        return ExtensionKind::MigrationSource;
    }

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'DonorPerfect';
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function description(): string
    {
        $adds = 'Brings your records over from DonorPerfect when you move to DonorOS: codes, donors, gifts, contacts, and narratives, over its API or from the files it exports. It only reads, and changes nothing in DonorPerfect.';

        return app(PublicDemo::class)->isEnabled()
            ? "{$adds} A public demo reaches no other system, so it is not offered here."
            : $adds;
    }

    public function settingsUrl(): ?string
    {
        return null;
    }

    public function filamentPlugin(): ?Plugin
    {
        return null;
    }
}
