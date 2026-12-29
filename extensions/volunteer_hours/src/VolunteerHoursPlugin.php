<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours;

use DonorOS\VolunteerHours\Filament\Pages\VolunteerHours;
use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * The pages the extension adds to the panel. Register each here: DonorOS
 * does not look for them.
 */
final class VolunteerHoursPlugin implements Plugin
{
    public function getId(): string
    {
        return 'ext_volunteer_hours';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            VolunteerHours::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
