<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToHome;
use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\ProvidesDemoData;
use App\Models\Constituent;
use Filament\Contracts\Plugin;
use RuntimeException;

/**
 * An extension that throws wherever the workspace asks it for something.
 */
final class FaultyExtension implements ContributesToConstituentProfile, ContributesToHome, DonorOSExtension, ProvidesDemoData
{
    /**
     * @param  list<string>  $throwsIn  The hooks that throw, by method name.
     */
    public function __construct(
        private readonly array $throwsIn = ['settingsUrl', 'filamentPlugin', 'homeWidgets', 'profileSections', 'profileActions', 'seedDemoData'],
    ) {}

    public function slug(): string
    {
        return 'faulty';
    }

    public function name(): string
    {
        return 'Raffle Tickets';
    }

    public function version(): string
    {
        return '0.9.0';
    }

    public function description(): string
    {
        return 'Draws a winner at the gala.';
    }

    public function settingsUrl(): ?string
    {
        $this->throwIn(__FUNCTION__);

        return null;
    }

    public function filamentPlugin(): ?Plugin
    {
        $this->throwIn(__FUNCTION__);

        return null;
    }

    public function homeWidgets(): array
    {
        $this->throwIn(__FUNCTION__);

        return [];
    }

    public function profileSections(): array
    {
        $this->throwIn(__FUNCTION__);

        return [];
    }

    public function profileActions(Constituent $constituent): array
    {
        $this->throwIn(__FUNCTION__);

        return [];
    }

    public function seedDemoData(): void
    {
        $this->throwIn(__FUNCTION__);
    }

    private function throwIn(string $hook): void
    {
        if (in_array($hook, $this->throwsIn, true)) {
            throw new RuntimeException('The raffle drum is empty.');
        }
    }
}
