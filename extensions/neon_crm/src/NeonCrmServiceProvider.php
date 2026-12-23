<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Contracts\Imports\ImportSource;
use App\Providers\ExtensionServiceProvider;
use App\Services\Imports\ImportSourceManager;
use App\Services\Json\ExactJsonReader;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\Reading\Pace;
use Illuminate\Contracts\Container\Container;

/**
 * Wires Neon CRM into DonorOS as a source to migrate from. Everything here
 * runs only while the extension is enabled.
 *
 * A public demo reaches no other server, so there no source is registered.
 */
final class NeonCrmServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new NeonCrmExtension;
    }

    protected function registerExtension(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/neon-crm.php', 'donoros-neon-crm');

        // The key is read whenever the API is asked for, so that nothing holds a key that has since changed.
        $this->app->bind(NeonCrmApi::class, fn (Container $app): NeonCrmApi => new NeonCrmApi(
            json: $app->make(ExactJsonReader::class),
            orgId: self::setting('org_id'),
            apiKey: self::setting('api_key'),
            apiUrl: self::setting('api_url') ?? 'https://api.neoncrm.com/v2',
            atOnce: $app->make(Pace::class)->atOnce,
            timeout: (int) config('donoros-neon-crm.timeout', 30),
            connectTimeout: (int) config('donoros-neon-crm.connect_timeout', 10),
        ));

        $this->app->bind(Pace::class, fn (): Pace => new Pace(
            atOnce: max(1, min(NeonCrmApi::MOST_AT_ONCE, (int) config('donoros-neon-crm.at_once', 3))),
            pageSize: max(1, min(NeonCrmApi::MOST, (int) config('donoros-neon-crm.page_size', NeonCrmApi::MOST))),
            seconds: (int) config('donoros-neon-crm.seconds_per_page', 12),
        ));

        $this->callAfterResolving(ImportSourceManager::class, function (ImportSourceManager $sources, Container $app): void {
            if ($app->make(PublicDemo::class)->isEnabled()) {
                return;
            }

            $sources->extend(NeonCrmSource::KEY, fn (Container $app): ImportSource => $app->make(NeonCrmSource::class));
        });
    }

    /**
     * A setting as text, or null when it is not set.
     */
    private static function setting(string $key): ?string
    {
        $value = config("donoros-neon-crm.{$key}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
