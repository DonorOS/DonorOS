<?php

declare(strict_types=1);

namespace DonorOS\Webhooks;

use DonorOS\Webhooks\Filament\Pages\WebhookDeliveries;
use DonorOS\Webhooks\Filament\Pages\Webhooks;
use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * What the extension adds to the panel: its two pages under Settings →
 * Extensions.
 */
final class WebhooksPlugin implements Plugin
{
    public function getId(): string
    {
        return 'donoros-webhooks';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            Webhooks::class,
            WebhookDeliveries::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
