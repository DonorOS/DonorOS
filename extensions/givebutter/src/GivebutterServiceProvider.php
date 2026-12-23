<?php

declare(strict_types=1);

namespace DonorOS\Givebutter;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Contracts\Imports\ImportSource;
use App\Providers\ExtensionServiceProvider;
use App\Services\Imports\ImportSourceManager;
use App\Services\Json\ExactJsonReader;
use DonorOS\Givebutter\Api\GivebutterApi;
use Illuminate\Contracts\Container\Container;

/**
 * Wires Givebutter into DonorOS as a source to migrate from. Everything
 * here runs only while the extension is enabled.
 *
 * A public demo reaches no other server, so there no source is registered.
 */
final class GivebutterServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new GivebutterExtension;
    }

    protected function registerExtension(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/givebutter.php', 'donoros-givebutter');

        // The key is read whenever the API is asked for, so that nothing holds a key that has since changed.
        $this->app->bind(GivebutterApi::class, fn (Container $app): GivebutterApi => new GivebutterApi(
            json: $app->make(ExactJsonReader::class),
            apiKey: self::setting('api_key'),
            apiUrl: self::setting('api_url') ?? 'https://api.givebutter.com',
            timeout: (int) config('donoros-givebutter.timeout', 30),
            connectTimeout: (int) config('donoros-givebutter.connect_timeout', 10),
        ));

        $source = $this->app->when(GivebutterSource::class);
        $source->needs('$pageSize')->give(fn (): int => (int) config('donoros-givebutter.page_size', GivebutterApi::MOST));
        $source->needs('$requestsPerStep')->give(fn (): int => (int) config('donoros-givebutter.requests_per_step', 15));

        $this->callAfterResolving(ImportSourceManager::class, function (ImportSourceManager $sources, Container $app): void {
            if ($app->make(PublicDemo::class)->isEnabled()) {
                return;
            }

            $sources->extend(GivebutterSource::KEY, fn (Container $app): ImportSource => $app->make(GivebutterSource::class));
        });
    }

    /**
     * A setting as text, or null when it is not set.
     */
    private static function setting(string $key): ?string
    {
        $value = config("donoros-givebutter.{$key}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
