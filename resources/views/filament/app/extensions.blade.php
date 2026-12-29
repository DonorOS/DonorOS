<x-filament-panels::page>
    <div class="flex max-w-3xl flex-col gap-6">
        @if ($groups === [])
            <div class="dos-card text-ink-muted p-8 text-center text-sm">No extensions are installed.</div>
        @endif

        @foreach ($groups as $group)
            <section class="flex flex-col gap-3" @if ($group['heading'] !== null) aria-labelledby="extensions-{{ $group['kind'] ?? 'features' }}-heading" @endif data-extension-group="{{ $group['kind'] ?? 'features' }}">
                @if ($group['heading'] !== null)
                    <div class="flex flex-col gap-1">
                        <h2 id="extensions-{{ $group['kind'] ?? 'features' }}-heading" class="dos-eyebrow">{{ $group['heading'] }}</h2>

                        @if ($group['kind'] === \App\Enums\ExtensionKind::PaymentGateway->value)
                            <p class="text-ink-muted text-sm">
                                Each takes gifts on the giving pages through a payment provider. The pages use the gateway that
                                <span class="dos-code">DONOROS_PAYMENT_GATEWAY</span> names.
                            </p>
                        @elseif ($group['kind'] === \App\Enums\ExtensionKind::MigrationSource->value)
                            <p class="text-ink-muted text-sm" data-migration-sources-note>
                                Each reads another system's records so that a migration can bring them into DonorOS, and changes nothing in
                                that system. None keeps the two systems in step: turn one on for a migration, and off once the migration is done.
                                @if ($importsUrl !== null)
                                    A migration starts under <a href="{{ $importsUrl }}" class="dos-link">Imports</a>.
                                @else
                                    A migration starts under Imports.
                                @endif
                            </p>
                        @endif
                    </div>
                @endif

                @php($nameTag = $group['heading'] === null ? 'h2' : 'h3')

                <ul class="dos-card divide-hairline flex flex-col divide-y" aria-label="{{ $group['heading'] ?? 'Installed extensions' }}">
                    @foreach ($group['extensions'] as $extension)
                        <li class="flex flex-wrap items-start justify-between gap-4 p-5" data-extension="{{ $extension['slug'] }}">
                            <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    {{-- Beneath a group's heading, the name is one level down. --}}
                                    <{{ $nameTag }} class="text-ink font-medium">{{ $extension['name'] }}</{{ $nameTag }}>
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

                                @if ($extension['abilities'] !== [])
                                    {{-- Who may use what it adds. The extension says, as each role of the core is a fixed list. --}}
                                    <ul class="text-ink-muted flex flex-col gap-0.5 text-sm" data-extension-abilities>
                                        @foreach ($extension['abilities'] as $ability)
                                            <li><span class="text-ink-soft">{{ $ability['label'] }}:</span> {{ $ability['roles'] }}</li>
                                        @endforeach
                                    </ul>
                                @endif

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
            </section>
        @endforeach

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
