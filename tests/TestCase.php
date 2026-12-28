<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Environment;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;
use Tests\Fixtures\FakeStripe;
use Tests\Fixtures\Mcp\TestSigningKeys;

abstract class TestCase extends BaseTestCase
{
    private const string ENABLED_EXTENSIONS = 'DONOROS_ENABLED_EXTENSIONS';

    /**
     * An extension's own tests run with the extension enabled, whatever
     * `phpunit.xml` enables, so that one placed in `extensions/` is tested
     * without a change to a file of the core.
     */
    public function createApplication()
    {
        $slug = $this->extensionUnderTest();

        if ($slug === null || in_array(BootsWithExtensionsDisabled::class, class_uses_recursive(static::class), true)) {
            return parent::createApplication();
        }

        $set = $_SERVER[self::ENABLED_EXTENSIONS] ?? $_ENV[self::ENABLED_EXTENSIONS] ?? getenv(self::ENABLED_EXTENSIONS);
        $enabled = array_filter(array_map(trim(...), explode(',', (string) $set)));

        return Environment::during(
            [self::ENABLED_EXTENSIONS => implode(',', array_unique([...$enabled, $slug]))],
            fn () => parent::createApplication(),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Pages render without a compiled Vite manifest.
        $this->withoutVite();

        // No test reaches the network. One that expects a request fakes its answer.
        Http::preventStrayRequests();

        // No test reaches Stripe. One that expects a request prepares its answer.
        FakeStripe::install();

        // Tokens are signed with a key made for the run, not one in the database.
        TestSigningKeys::install();
    }

    protected function tearDown(): void
    {
        // The host names a request was held to stay set for the process.
        Request::setTrustedHosts([]);

        parent::tearDown();
    }

    /**
     * The extension whose tests these are: the `<slug>` of a test kept in
     * `extensions/<slug>/tests`.
     */
    private function extensionUnderTest(): ?string
    {
        $file = property_exists(static::class, '__filename') ? str_replace('\\', '/', (string) static::$__filename) : '';

        return preg_match('#/extensions/([a-z][a-z0-9_]*)/tests/#', $file, $match) === 1 ? $match[1] : null;
    }
}
