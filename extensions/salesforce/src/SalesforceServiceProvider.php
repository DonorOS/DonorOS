<?php

declare(strict_types=1);

namespace DonorOS\Salesforce;

use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\PublicDemo;
use App\Contracts\Imports\ImportSource;
use App\Providers\ExtensionServiceProvider;
use App\Services\Imports\ImportSourceManager;
use App\Services\Json\ExactJsonReader;
use DonorOS\Salesforce\Api\SalesforceApi;
use DonorOS\Salesforce\Api\SalesforceSession;
use DonorOS\Salesforce\Mapping\SoftCredits;
use Illuminate\Contracts\Container\Container;

/**
 * Wires Salesforce into DonorOS as a source to migrate from. Everything
 * here runs only while the extension is enabled.
 *
 * A public demo reaches no other server, so there no source is registered.
 */
final class SalesforceServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new SalesforceExtension;
    }

    protected function registerExtension(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/salesforce.php', 'donoros-salesforce');

        // One for the process, so that a token is asked for once and not for every page.
        $this->app->singleton(SalesforceSession::class);

        // The settings are read whenever the API is asked for, so that nothing holds one that has since changed.
        $this->app->bind(SalesforceApi::class, fn (Container $app): SalesforceApi => new SalesforceApi(
            json: $app->make(ExactJsonReader::class),
            session: $app->make(SalesforceSession::class),
            url: self::setting('url'),
            clientId: self::setting('client_id'),
            clientSecret: self::setting('client_secret'),
            version: self::setting('api_version') ?? 'v62.0',
            timeout: (int) config('donoros-salesforce.timeout', 30),
            connectTimeout: (int) config('donoros-salesforce.connect_timeout', 10),
        ));

        $this->app->when(SalesforceSource::class)->needs('$pageSize')->give(fn (): int => (int) config('donoros-salesforce.page_size', 200));
        $this->app->when(SoftCredits::class)->needs('$givingRoles')->give(fn (): array => self::roles());

        $this->callAfterResolving(ImportSourceManager::class, function (ImportSourceManager $sources, Container $app): void {
            if ($app->make(PublicDemo::class)->isEnabled()) {
                return;
            }

            $sources->extend(SalesforceSource::KEY, fn (Container $app): ImportSource => $app->make(SalesforceSource::class));
        });
    }

    /**
     * A setting as text, or null when it is not set.
     */
    private static function setting(string $key): ?string
    {
        $value = config("donoros-salesforce.{$key}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * The contact roles that give a soft credit, as they are compared.
     *
     * @return list<string>
     */
    private static function roles(): array
    {
        $roles = array_map(trim(...), explode(',', mb_strtolower(self::setting('soft_credit_roles') ?? 'Soft Credit, Matched Donor')));

        return array_values(array_filter($roles, fn (string $role): bool => $role !== ''));
    }
}
