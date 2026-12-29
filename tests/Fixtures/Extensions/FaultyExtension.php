<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToGift;
use App\Contracts\Extensions\ContributesToHome;
use App\Contracts\Extensions\Data\GiftSection;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\ProvidesDemoData;
use App\Models\Constituent;
use App\Models\Gift;
use Filament\Contracts\Plugin;
use Filament\Widgets\Widget;
use RuntimeException;

/**
 * An extension that throws wherever the workspace asks it for something.
 * Given widgets or sections, it adds those, to be drawn by the core.
 */
final class FaultyExtension implements ContributesToConstituentProfile, ContributesToGift, ContributesToHome, DonorOSExtension, ProvidesDemoData
{
    /**
     * @param  list<string>  $throwsIn  The hooks that throw, by method name.
     * @param  list<class-string<Widget>>  $widgets
     * @param  list<ProfileSection>  $sections
     * @param  list<GiftSection>  $giftSections
     */
    public function __construct(
        private readonly array $throwsIn = ['settingsUrl', 'filamentPlugin', 'homeWidgets', 'profileSections', 'profileActions', 'giftSections', 'giftActions', 'seedDemoData'],
        private readonly array $widgets = [],
        private readonly array $sections = [],
        private readonly array $giftSections = [],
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

        return $this->widgets;
    }

    public function profileSections(): array
    {
        $this->throwIn(__FUNCTION__);

        return $this->sections;
    }

    public function profileActions(Constituent $constituent): array
    {
        $this->throwIn(__FUNCTION__);

        return [];
    }

    public function giftSections(): array
    {
        $this->throwIn(__FUNCTION__);

        return $this->giftSections;
    }

    public function giftActions(Gift $gift): array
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
