@php
    use App\Filament\Pages\Settings;
@endphp

<div class="dos-card ring-warning-600/30 dark:ring-warning-400/30 flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm" data-receipt-readiness>
    <div>
        <p class="text-ink font-medium">Receipts need the organization's legal name and EIN</p>
        <p class="text-ink-soft">A receipt must name the organization that issues it. Add both in Settings, and receipts can be issued.</p>
    </div>
    @if (! request()->routeIs(Settings::getRouteName()))
        <x-filament::button tag="a" color="gray" :href="Settings::getUrl()">Open Settings</x-filament::button>
    @endif
</div>
