<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToHome;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\Ability;
use App\Models\Constituent;
use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Notifications\Notification;

/**
 * An extension that exists only in tests. It takes part in every hook the
 * core offers.
 */
final class SampleExtension implements ContributesToConstituentProfile, ContributesToHome, DonorOSExtension
{
    public function __construct(
        private readonly string $slug = 'sample',
        private readonly string $name = 'Sample Extension',
    ) {}

    public function slug(): string
    {
        return $this->slug;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function version(): string
    {
        return '2.4.1';
    }

    public function description(): string
    {
        return 'Shows how an extension takes part in the workspace.';
    }

    public function settingsUrl(): ?string
    {
        return 'https://donoros.test/settings/extensions/'.$this->slug;
    }

    public function filamentPlugin(): ?Plugin
    {
        return null;
    }

    public function homeWidgets(): array
    {
        return [SampleHomeWidget::class];
    }

    public function profileSections(): array
    {
        return [
            new ProfileSection('attendance', 'Attendance', SampleProfileSection::class),
            new ProfileSection('notes', 'Pastoral notes', SampleProfileSection::class, Ability::ManageConstituents),
        ];
    }

    public function profileActions(Constituent $constituent): array
    {
        return [
            Action::make('ext_sample_check_in')
                ->label('Check in')
                ->authorize(Ability::ManageConstituents)
                ->action(fn () => Notification::make()->success()->title("Checked in {$constituent->display_name}")->send()),
        ];
    }
}
