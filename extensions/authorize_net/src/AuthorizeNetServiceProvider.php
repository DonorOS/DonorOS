<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Contracts\Payments\PaymentGateway;
use App\Providers\ExtensionServiceProvider;
use App\Services\Payments\PaymentGatewayManager;
use DonorOS\AuthorizeNet\Console\PruneCheckoutsCommand;
use DonorOS\AuthorizeNet\Data\Credentials;
use DonorOS\AuthorizeNet\Services\ApiClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;

/**
 * Wires Authorize.net into DonorOS. Everything here but the migrations runs
 * only while the extension is enabled.
 *
 * A public demo reaches no other server, so there the extension registers
 * no gateway and no route.
 */
final class AuthorizeNetServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new AuthorizeNetExtension;
    }

    protected function migrations(): string
    {
        return __DIR__.'/../database/migrations';
    }

    protected function registerExtension(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/authorize-net.php', 'donoros-authorize-net');

        // The credentials are read whenever they are asked for, so that
        // nothing holds a key that has since changed.
        $this->app->bind(Credentials::class, fn (): Credentials => Credentials::fromConfig((array) config('donoros-authorize-net')));

        $this->app->when(ApiClient::class)->needs('$timeout')->give(fn (): int => (int) config('donoros-authorize-net.timeout', 20));
        $this->app->when(ApiClient::class)->needs('$connectTimeout')->give(fn (): int => (int) config('donoros-authorize-net.connect_timeout', 5));
        $this->app->when(AuthorizeNetGateway::class)->needs('$feeBasisPoints')->give(fn (): int => (int) config('donoros-authorize-net.fee_basis_points', 290));
        $this->app->when(AuthorizeNetGateway::class)->needs('$feeFixedCents')->give(fn (): int => (int) config('donoros-authorize-net.fee_fixed_cents', 30));

        // Registered as any gateway is: by name, with the manager. Whether
        // this is a public demo is asked then, once every provider has
        // registered.
        $this->callAfterResolving(PaymentGatewayManager::class, function (PaymentGatewayManager $gateways, Container $app): void {
            if ($app->make(PublicDemo::class)->isEnabled()) {
                return;
            }

            $gateways->extend(
                AuthorizeNetGateway::PROVIDER,
                fn (Container $app): PaymentGateway => $app->make(AuthorizeNetGateway::class),
            );
        });
    }

    protected function bootExtension(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'donoros-authorize-net');

        $this->commands([PruneCheckoutsCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneCheckoutsCommand::class)->dailyAt('03:40');
        });

        if (! $this->app->make(PublicDemo::class)->isEnabled()) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }
    }
}
