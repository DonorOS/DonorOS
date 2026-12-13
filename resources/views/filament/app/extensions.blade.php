<x-filament-panels::page>
    <div class="flex max-w-3xl flex-col gap-6">
        @if ($extensions === [])
            <div class="dos-card text-ink-muted p-8 text-center text-sm">No extensions are installed.</div>
        @else
            <ul class="dos-card divide-hairline flex flex-col divide-y" aria-label="Installed extensions">
                @foreach ($extensions as $extension)
                    <li class="flex flex-wrap items-start justify-between gap-4 p-5" data-extension="{{ $extension['slug'] }}">
                        <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-ink font-medium">{{ $extension['name'] }}</h2>
                                <span class="dos-code text-ink-muted">{{ $extension['version'] }}</span>
                                <x-filament::badge :color="$extension['enabled'] ? 'success' : 'gray'" size="sm">
                                    {{ $extension['enabled'] ? 'Active' : 'Inactive' }}
                                </x-filament::badge>
                            </div>

                            <p class="text-ink-soft text-sm">{{ $extension['description'] }}</p>

                            @unless ($extension['enabled'])
                                <p class="text-ink-muted text-sm">
                                    To turn it on, add <span class="dos-code">{{ $extension['slug'] }}</span> to
                                    <span class="dos-code">DONOROS_ENABLED_EXTENSIONS</span>.
                                </p>
                            @endunless
                        </div>

                        @if ($extension['settingsUrl'] !== null)
                            <x-filament::button tag="a" :href="$extension['settingsUrl']" color="gray" size="sm">Configure</x-filament::button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($missing !== [])
            <p class="text-warning-700 dark:text-warning-400 text-sm" data-missing-extensions>
                <span class="dos-code">DONOROS_ENABLED_EXTENSIONS</span> names
                @foreach ($missing as $slug)<span class="dos-code">{{ $slug }}</span>@if (! $loop->last), @endif @endforeach,
                which {{ count($missing) === 1 ? 'is' : 'are' }} not installed.
            </p>
        @endif

        <p class="text-ink-muted text-sm">
            An extension is installed with DonorOS and turned on in its environment, with
            <span class="dos-code">DONOROS_ENABLED_EXTENSIONS</span>. A change takes effect when the application restarts.
        </p>
    </div>
</x-filament-panels::page>
