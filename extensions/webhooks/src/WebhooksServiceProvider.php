<?php

declare(strict_types=1);

namespace DonorOS\Webhooks;

use App\Contracts\Events\DomainEvent;
use App\Contracts\Extensions\DonorOSExtension;
use App\Providers\ExtensionServiceProvider;
use DonorOS\Webhooks\Console\PruneDeliveriesCommand;
use DonorOS\Webhooks\Contracts\HostResolver;
use DonorOS\Webhooks\Listeners\QueueWebhookDeliveries;
use DonorOS\Webhooks\Services\DnsHostResolver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

/**
 * Wires Outbound Webhooks into DonorOS. Everything here but the migrations
 * runs only while the extension is enabled.
 */
final class WebhooksServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new WebhooksExtension;
    }

    protected function migrations(): string
    {
        return __DIR__.'/../database/migrations';
    }

    protected function registerExtension(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/webhooks.php', 'donoros-webhooks');

        $this->app->bind(HostResolver::class, DnsHostResolver::class);

        // An address names an endpoint by its id. Any other key is answered
        // as a missing page before it reaches a query. Set here, so that it
        // is in place before the panel draws the page's route.
        Route::pattern('endpoint', '[0-9]{1,18}');
    }

    protected function bootExtension(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'donoros-webhooks');

        Event::listen(DomainEvent::class, QueueWebhookDeliveries::class);

        $this->commands([PruneDeliveriesCommand::class]);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneDeliveriesCommand::class)->dailyAt('03:30');
        });
    }
}
