<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use Filament\Contracts\Plugin;

/**
 * Bloomerang: a source an organization migrates from. It adds no page to
 * the workspace. Its connection is shown with the other sources, under
 * Settings, Imports.
 */
final class BloomerangExtension implements DonorOSExtension
{
    public const string SLUG = 'bloomerang';

    public const string VERSION = '0.1.0';

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'Bloomerang';
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function description(): string
    {
        $adds = 'Reads funds, campaigns, constituents, transactions, notes, and interactions from Bloomerang, for a migration to DonorOS. It changes nothing in Bloomerang.';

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
