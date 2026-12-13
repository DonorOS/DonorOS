<?php

declare(strict_types=1);

namespace DonorOS\Webhooks;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\ProvidesDemoData;
use DonorOS\Webhooks\Actions\SeedDemoEndpointAction;
use DonorOS\Webhooks\Filament\Pages\Webhooks;
use Filament\Contracts\Plugin;

/**
 * Outbound Webhooks: a signed request to an address the organization
 * chooses, whenever an event it subscribed to is raised.
 */
final class WebhooksExtension implements DonorOSExtension, ProvidesDemoData
{
    public const string SLUG = 'webhooks';

    public const string VERSION = '1.0.0';

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'Outbound Webhooks';
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function description(): string
    {
        return 'Sends a signed request to an address you choose when a gift, batch, receipt, constituent, or recurring plan changes.';
    }

    public function settingsUrl(): string
    {
        return Webhooks::getUrl();
    }

    public function filamentPlugin(): Plugin
    {
        return new WebhooksPlugin;
    }

    public function seedDemoData(): void
    {
        app(SeedDemoEndpointAction::class)->handle();
    }
}
