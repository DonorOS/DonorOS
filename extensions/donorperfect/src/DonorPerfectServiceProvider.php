<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Contracts\Imports\ImportSource;
use App\Providers\ExtensionServiceProvider;
use App\Services\Imports\ImportSourceManager;
use DonorOS\DonorPerfect\Api\DonorPerfectApi;
use DonorOS\DonorPerfect\Reading\ApiTables;
use DonorOS\DonorPerfect\Reading\FileTables;
use DonorOS\DonorPerfect\Reading\Tables;
use Illuminate\Contracts\Container\Container;

/**
 * Wires DonorPerfect into DonorOS as a source to migrate from. Everything
 * here runs only while the extension is enabled.
 *
 * A public demo reaches no other server and no file of its own, so there no
 * source is registered.
 */
final class DonorPerfectServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new DonorPerfectExtension;
    }

    protected function registerExtension(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/donorperfect.php', 'donoros-donorperfect');

        // The settings are read whenever the source is asked for, so that nothing holds a key that has since changed.
        $this->app->bind(DonorPerfectApi::class, fn (): DonorPerfectApi => new DonorPerfectApi(
            apiKey: self::setting('api_key'),
            apiUrl: self::setting('api_url') ?? 'https://www.donorperfect.net/prod/xmlrequest.asp',
            timeout: (int) config('donoros-donorperfect.timeout', 45),
            connectTimeout: (int) config('donoros-donorperfect.connect_timeout', 10),
        ));

        $this->app->when(DonorPerfectSource::class)->needs(Tables::class)->give(function (Container $app): ?Tables {
            $path = self::setting('export_path');

            return match (true) {
                $path !== null => new FileTables($path),
                $app->make(DonorPerfectApi::class)->isConnected() => $app->make(ApiTables::class),
                default => null,
            };
        });

        $this->app->when(DonorPerfectSource::class)->needs('$pageSize')->give(fn (): int => (int) config('donoros-donorperfect.page_size', 250));

        $this->callAfterResolving(ImportSourceManager::class, function (ImportSourceManager $sources, Container $app): void {
            if ($app->make(PublicDemo::class)->isEnabled()) {
                return;
            }

            $sources->extend(DonorPerfectSource::KEY, fn (Container $app): ImportSource => $app->make(DonorPerfectSource::class));
        });
    }

    /**
     * A setting as text, or null when it is not set.
     */
    private static function setting(string $key): ?string
    {
        $value = config("donoros-donorperfect.{$key}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
