<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Contracts\Imports\ImportSource;
use App\Providers\ExtensionServiceProvider;
use App\Services\Imports\ImportSourceManager;
use App\Services\Json\ExactJsonReader;
use DonorOS\Bloomerang\Api\BloomerangApi;
use Illuminate\Contracts\Container\Container;

/**
 * Wires Bloomerang into DonorOS as a source to migrate from. Everything
 * here runs only while the extension is enabled.
 *
 * A public demo reaches no other server, so there no source is registered.
 */
final class BloomerangServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new BloomerangExtension;
    }

    protected function registerExtension(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bloomerang.php', 'donoros-bloomerang');

        // The key is read whenever the API is asked for, so that nothing holds a key that has since changed.
        $this->app->bind(BloomerangApi::class, fn (Container $app): BloomerangApi => new BloomerangApi(
            json: $app->make(ExactJsonReader::class),
            apiKey: self::setting('api_key'),
            apiUrl: self::setting('api_url') ?? 'https://api.bloomerang.co/v2',
            timeout: (int) config('donoros-bloomerang.timeout', 30),
            connectTimeout: (int) config('donoros-bloomerang.connect_timeout', 10),
        ));

        $this->app->when(BloomerangSource::class)->needs('$pageSize')->give(fn (): int => (int) config('donoros-bloomerang.page_size', BloomerangApi::MOST));

        $this->callAfterResolving(ImportSourceManager::class, function (ImportSourceManager $sources, Container $app): void {
            if ($app->make(PublicDemo::class)->isEnabled()) {
                return;
            }

            $sources->extend(BloomerangSource::KEY, fn (Container $app): ImportSource => $app->make(BloomerangSource::class));
        });
    }

    /**
     * A setting as text, or null when it is not set.
     */
    private static function setting(string $key): ?string
    {
        $value = config("donoros-bloomerang.{$key}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
