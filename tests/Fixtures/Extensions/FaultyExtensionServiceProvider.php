<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Extensions\DonorOSExtension;
use App\Providers\ExtensionServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

/**
 * The provider of an extension that throws at one stage of starting. It
 * leaves a mark for each stage it finished.
 */
final class FaultyExtensionServiceProvider extends ExtensionServiceProvider
{
    /**
     * @param  string|null  $throwsIn  `makeExtension`, `registerExtension`, `migrations`, or `bootExtension`.
     */
    public function __construct(
        Application $app,
        private readonly ?string $throwsIn = null,
    ) {
        parent::__construct($app);
    }

    protected function makeExtension(): DonorOSExtension
    {
        $this->throwIn(__FUNCTION__);

        return new FaultyExtension([]);
    }

    protected function migrations(): ?string
    {
        $this->throwIn(__FUNCTION__);

        return null;
    }

    protected function registerExtension(): void
    {
        $this->throwIn(__FUNCTION__);

        $this->app->instance('faulty.registered', true);
    }

    protected function bootExtension(): void
    {
        $this->throwIn(__FUNCTION__);

        $this->app->instance('faulty.booted', true);
    }

    private function throwIn(string $stage): void
    {
        if ($stage === $this->throwsIn) {
            throw new RuntimeException('The raffle drum is empty.');
        }
    }
}
