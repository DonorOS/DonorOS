<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet;

use App\Contracts\Extensions\DeclaresKind;
use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Enums\ExtensionKind;
use Filament\Contracts\Plugin;

/**
 * Authorize.net: a payment gateway for gifts by card. It adds no page to
 * the workspace. Its connection is shown with the other gateways, under
 * Settings.
 */
final class AuthorizeNetExtension implements DeclaresKind, DonorOSExtension
{
    public const string SLUG = 'authorize_net';

    public const string VERSION = '0.1.0';

    public function kind(): ExtensionKind
    {
        return ExtensionKind::PaymentGateway;
    }

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'Authorize.net';
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function description(): string
    {
        $adds = 'Takes gifts by card through Authorize.net, on the payment page Authorize.net hosts.';

        return app(PublicDemo::class)->isEnabled()
            ? "{$adds} A public demo reaches no payment provider, so it is not connected here."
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
