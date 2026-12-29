<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Extensions\ContributesToAi;
use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToGift;
use App\Contracts\Extensions\ContributesToHome;
use App\Contracts\Extensions\ContributesToReports;
use App\Contracts\Extensions\Data\ExtensionAbility;
use App\Contracts\Extensions\Data\GiftSection;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Contracts\Extensions\Data\ReportCard;
use App\Contracts\Extensions\DeclaresAbilities;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\Ability;
use App\Enums\UserRole;
use App\Models\Constituent;
use App\Models\Gift;
use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Notifications\Notification;

/**
 * An extension that exists only in tests. It takes part in every hook the
 * core offers.
 */
final class SampleExtension implements ContributesToAi, ContributesToConstituentProfile, ContributesToGift, ContributesToHome, ContributesToReports, DeclaresAbilities, DonorOSExtension
{
    /**
     * The ability the extension declares under its usual slug.
     */
    public const string SEATING = 'sample.use-seating';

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

    public function abilities(): array
    {
        return [
            new ExtensionAbility($this->seating(), 'Use the seating chart', [UserRole::Development]),
        ];
    }

    public function giftSections(): array
    {
        return [
            new GiftSection('seats', 'Seats', SampleGiftSection::class),
            new GiftSection('box-office', 'Box office', SampleGiftSection::class, Ability::ManageGifts, $this->seating()),
        ];
    }

    public function giftActions(Gift $gift): array
    {
        return [
            Action::make('ext_sample_seat')
                ->label('Seat the donor')
                ->authorize($this->seating())
                ->action(fn () => Notification::make()->success()->title("Seated the donor of gift {$gift->id}")->send()),
        ];
    }

    public function reportCards(): array
    {
        return [
            new ReportCard('attendance', 'Attendance', 'Who came to each event.', 'https://donoros.test/reports/attendance'),
            new ReportCard('seating', 'Seating chart', 'Who sits where.', 'https://donoros.test/reports/seating', extensionAbility: $this->seating()),
        ];
    }

    /**
     * Its tools are named for its usual slug, so it offers them only under it.
     */
    public function aiTools(): array
    {
        return $this->slug === 'sample' ? [SampleTool::class, SampleWritingTool::class] : [];
    }

    private function seating(): string
    {
        return $this->slug.'.use-seating';
    }
}
