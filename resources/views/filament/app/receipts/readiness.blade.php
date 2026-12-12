@php
    use App\Enums\Ability;
    use App\Filament\Pages\Settings;
@endphp

<div class="dos-card ring-warning-600/30 dark:ring-warning-400/30 flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm" data-receipt-readiness>
    <div>
        <p class="text-ink font-medium">Receipts need the organization's legal name and EIN</p>
        <p class="text-ink-soft">
            A receipt must name the organization that issues it.
            @can(Ability::ManageSettings)
                Add both in Settings, and receipts can be issued.
            @else
                Ask an admin to add both in Settings, and receipts can be issued.
            @endcan
        </p>
    </div>
    @can(Ability::ManageSettings)
        @if (! request()->routeIs(Settings::getRouteName()))
            <x-filament::button tag="a" color="gray" :href="Settings::getUrl()">Open Settings</x-filament::button>
        @endif
    @endcan
</div>
