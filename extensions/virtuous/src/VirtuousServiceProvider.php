<?php

declare(strict_types=1);

namespace DonorOS\Virtuous;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Contracts\Imports\ImportSource;
use App\Providers\ExtensionServiceProvider;
use App\Services\Imports\ImportSourceManager;
use App\Services\Json\ExactJsonReader;
use DonorOS\Virtuous\Api\VirtuousApi;
use Illuminate\Contracts\Container\Container;

/**
 * Wires Virtuous into DonorOS as a source to migrate from. Everything here
 * runs only while the extension is enabled.
 *
 * A public demo reaches no other server, so there no source is registered.
 */
final class VirtuousServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new VirtuousExtension;
    }

    protected function registerExtension(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/virtuous.php', 'donoros-virtuous');

        // The key is read whenever the API is asked for, so that nothing holds a key that has since changed.
        $this->app->bind(VirtuousApi::class, fn (Container $app): VirtuousApi => new VirtuousApi(
            json: $app->make(ExactJsonReader::class),
            apiKey: self::setting('api_key'),
            apiUrl: self::setting('api_url') ?? 'https://api.virtuoussoftware.com',
            timeout: (int) config('donoros-virtuous.timeout', 30),
            connectTimeout: (int) config('donoros-virtuous.connect_timeout', 10),
        ));

        $this->app->when(VirtuousSource::class)->needs('$pageSize')->give(fn (): int => (int) config('donoros-virtuous.page_size', 500));

        $this->callAfterResolving(ImportSourceManager::class, function (ImportSourceManager $sources, Container $app): void {
            if ($app->make(PublicDemo::class)->isEnabled()) {
                return;
            }

            $sources->extend(VirtuousSource::KEY, fn (Container $app): ImportSource => $app->make(VirtuousSource::class));
        });
    }

    /**
     * A setting as text, or null when it is not set.
     */
    private static function setting(string $key): ?string
    {
        $value = config("donoros-virtuous.{$key}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
