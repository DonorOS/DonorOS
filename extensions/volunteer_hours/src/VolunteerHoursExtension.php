<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours;

use App\Contracts\Extensions\ContributesToAi;
use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToReports;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Contracts\Extensions\Data\ReportCard;
use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\ProvidesDemoData;
use App\Enums\Ability;
use App\Enums\ConstituentType;
use App\Models\Constituent;
use DonorOS\VolunteerHours\Actions\SeedDemoShiftsAction;
use DonorOS\VolunteerHours\Filament\LogShift;
use DonorOS\VolunteerHours\Filament\Pages\VolunteerHours;
use DonorOS\VolunteerHours\Livewire\ProfileHours;
use DonorOS\VolunteerHours\Mcp\ListVolunteerHoursTool;
use Filament\Contracts\Plugin;
use Filament\Support\Icons\Heroicon;

/**
 * Volunteer Hours: everything it adds to DonorOS, in one place.
 *
 * Start here. The class says who the extension is, and implements one
 * contract for each thing it adds. DonorOS asks it for them, and only while
 * the extension is enabled. Leave out a contract you do not need.
 *
 * Nothing here does any work. It names the classes that do.
 */
final class VolunteerHoursExtension implements ContributesToAi, ContributesToConstituentProfile, ContributesToReports, DonorOSExtension, ProvidesDemoData
{
    /**
     * The slug is the name of the directory, what turns the extension on in
     * `DONOROS_ENABLED_EXTENSIONS`, and the beginning of each table,
     * action, and tool it adds. It never changes once people use it.
     */
    public const string SLUG = 'volunteer_hours';

    public const string VERSION = '1.0.0';

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'Volunteer Hours';
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function description(): string
    {
        return 'Keeps the time people give beside what they give.';
    }

    /**
     * There is nothing to set, so there is no settings page to lead to.
     */
    public function settingsUrl(): ?string
    {
        return null;
    }

    /**
     * The pages it adds to the workspace.
     */
    public function filamentPlugin(): Plugin
    {
        return new VolunteerHoursPlugin;
    }

    /**
     * A card on each profile. The ability says who sees it: DonorOS checks
     * it before the section is drawn.
     */
    public function profileSections(): array
    {
        return [
            new ProfileSection('hours', 'Volunteer hours', ProfileHours::class, Ability::ViewConstituents),
        ];
    }

    /**
     * An action under More on a profile. Organizations do not work shifts,
     * so it is offered for a person only.
     */
    public function profileActions(Constituent $constituent): array
    {
        return $constituent->type === ConstituentType::Individual ? [LogShift::action($constituent)] : [];
    }

    /**
     * A card on Views & Reports that leads to the extension's own page.
     */
    public function reportCards(): array
    {
        return [
            new ReportCard(
                key: 'hours',
                title: 'Volunteer Hours',
                description: 'Every shift people have given, the latest first.',
                url: VolunteerHours::getUrl(),
                icon: Heroicon::OutlinedClock,
                ability: Ability::ViewConstituents,
            ),
        ];
    }

    /**
     * What an AI connection, and the assistant in the workspace, may read.
     */
    public function aiTools(): array
    {
        return [ListVolunteerHoursTool::class];
    }

    /**
     * Sample records, asked for only when a public demo is set up.
     */
    public function seedDemoData(): void
    {
        app(SeedDemoShiftsAction::class)->handle();
    }
}
