<?php

declare(strict_types=1);

namespace DonorOS\Salesforce;

use App\Contracts\Extensions\DeclaresKind;
use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Enums\ExtensionKind;
use Filament\Contracts\Plugin;

/**
 * Salesforce with the Nonprofit Success Pack: a source an organization
 * migrates from. It adds no page to the workspace. Its connection is shown
 * with the other sources, under Settings, Imports.
 */
final class SalesforceExtension implements DeclaresKind, DonorOSExtension
{
    public const string SLUG = 'salesforce';

    public const string NAME = 'Salesforce (Nonprofit Success Pack)';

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
        return self::NAME;
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function description(): string
    {
        $adds = 'Brings your records over from Salesforce with the Nonprofit Success Pack (NPSP) when you move to DonorOS: funds, campaigns, contacts and organizations, donations and their payments, and past activities. It only reads, and changes nothing in Salesforce.';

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
