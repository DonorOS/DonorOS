<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours;

use App\Contracts\Extensions\DonorOSExtension;
use App\Events\ConstituentMerged;
use App\Providers\ExtensionServiceProvider;
use DonorOS\VolunteerHours\Listeners\KeepHoursThroughMerge;
use DonorOS\VolunteerHours\Livewire\ProfileHours;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * Wires the extension into DonorOS.
 *
 * `bootExtension()` runs only while the extension is enabled, so that a
 * disabled one adds no view, route, listener, or schedule. Do not override
 * `register()` or `boot()`: they are what makes that so. The migrations
 * load either way, so that turning the extension on is a change of
 * configuration and nothing else.
 */
final class VolunteerHoursServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new VolunteerHoursExtension;
    }

    protected function migrations(): string
    {
        return __DIR__.'/../database/migrations';
    }

    protected function bootExtension(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'donoros-volunteer-hours');

        // A section on a profile is a Livewire component, registered by name.
        Livewire::component('donoros-volunteer-hours.profile-hours', ProfileHours::class);

        // What happens to a person in the core is followed here.
        Event::listen(ConstituentMerged::class, KeepHoursThroughMerge::class);
    }
}
