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
                                @if ($extension['problem'] !== null)
                                    <x-filament::badge color="warning" size="sm">
                                        {{ $extension['incompatible'] ? 'Not compatible' : 'Could not start' }}
                                    </x-filament::badge>
                                @else
                                    <x-filament::badge :color="$extension['enabled'] ? 'success' : 'gray'" size="sm">
                                        {{ $extension['enabled'] ? 'Active' : 'Inactive' }}
                                    </x-filament::badge>
                                @endif
                            </div>

                            <p class="text-ink-soft text-sm">{{ $extension['description'] }}</p>

                            @if ($extension['problem'] !== null)
                                <p class="text-warning-700 dark:text-warning-400 text-sm break-words" data-extension-problem>
                                    @if ($extension['incompatible'])
                                        {{ $extension['problem'] }} It is not run.
                                    @else
                                        It was set aside, and the rest of DonorOS carries on without it. The application's log has the details.
                                        <span class="dos-code">{{ $extension['problem'] }}</span>
                                    @endif
                                </p>
                            @elseif (! $extension['enabled'])
                                <p class="text-ink-muted text-sm">
                                    To turn it on, add <span class="dos-code">{{ $extension['slug'] }}</span> to
                                    <span class="dos-code">DONOROS_ENABLED_EXTENSIONS</span>.
                                </p>
                            @endif
                        </div>

                        @if ($extension['settingsUrl'] !== null)
                            <x-filament::button tag="a" :href="$extension['settingsUrl']" color="gray" size="sm">Configure</x-filament::button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($unloaded !== [])
            <div class="flex flex-col gap-2" data-unloaded-extensions>
                <h2 class="text-ink text-sm font-medium">Could not be loaded</h2>
                <ul class="dos-card divide-hairline flex flex-col divide-y">
                    @foreach ($unloaded as $name => $reason)
                        <li class="flex flex-col gap-1 p-4 text-sm">
                            <span class="dos-code text-ink break-all">{{ $name }}</span>
                            <span class="text-warning-700 dark:text-warning-400 break-words">{{ $reason }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($missing !== [])
            <p class="text-warning-700 dark:text-warning-400 text-sm" data-missing-extensions>
                <span class="dos-code">DONOROS_ENABLED_EXTENSIONS</span> names
                @foreach ($missing as $slug)<span class="dos-code">{{ $slug }}</span>@if (! $loop->last), @endif @endforeach,
                which {{ count($missing) === 1 ? 'is' : 'are' }} not installed.
            </p>
        @endif

        <p class="text-ink-muted text-sm">
            An extension is installed with DonorOS, or placed in a directory of its own under
            <span class="dos-code">extensions/</span>, and turned on in the environment with
            <span class="dos-code">DONOROS_ENABLED_EXTENSIONS</span>. A change takes effect when the application restarts.
            This is DonorOS <span class="dos-code">{{ $version }}</span>.
        </p>
    </div>
</x-filament-panels::page>
