<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        @if ($migrations !== [])
            <section class="flex flex-col gap-3" aria-labelledby="imports-migrations-heading" data-imports-migrations>
                <h2 id="imports-migrations-heading" class="dos-eyebrow">Migrations</h2>
                <ul class="dos-card divide-hairline divide-y text-sm">
                    @foreach ($migrations as $migration)
                        <li class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 px-4 py-3">
                            <div class="flex min-w-0 flex-col gap-0.5">
                                <a href="{{ $migration['url'] }}" class="dos-link font-medium">Migration from {{ $migration['source'] }}</a>
                                <span class="text-ink-soft">{{ $migration['kinds'] }}</span>
                            </div>
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                                <span class="text-ink-muted tabular-nums">{{ $migration['started'] }}</span>
                                <x-filament::badge :color="$migration['color']">{{ $migration['status'] }}</x-filament::badge>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="flex flex-col gap-3" aria-labelledby="imports-runs-heading">
            @if ($migrations !== [] || $sources !== [])
                <h2 id="imports-runs-heading" class="dos-eyebrow">Imports</h2>
            @else
                <h2 id="imports-runs-heading" class="sr-only">Imports</h2>
            @endif
            {{ $this->table }}
        </section>

        @if ($sources !== [])
            <section class="flex flex-col gap-3" aria-labelledby="imports-sources-heading" data-imports-sources>
                <h2 id="imports-sources-heading" class="dos-eyebrow">Other systems</h2>
                <ul class="dos-card divide-hairline divide-y text-sm">
                    @foreach ($sources as $source)
                        <li class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 px-4 py-3" data-imports-source="{{ $source['key'] }}">
                            <div class="flex min-w-0 max-w-2xl flex-col gap-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-ink font-medium">{{ $source['label'] }}</span>
                                    <x-filament::badge :color="$source['isConnected'] ? 'success' : 'gray'">{{ $source['isConnected'] ? 'Connected' : 'Not connected' }}</x-filament::badge>
                                </div>
                                @if ($source['isConnected'])
                                    <p class="text-ink-soft">
                                        DonorOS reads its {{ \Illuminate\Support\Arr::join($source['kinds'], ', ', ' and ') }}, and changes nothing there.
                                    </p>
                                @else
                                    {{-- The source names its own environment variables. One that names none is described in general terms. --}}
                                    <p class="text-ink-soft" data-imports-source-setup>
                                        To connect,
                                        @if ($source['variables'] === [])
                                            set its keys in the environment as its documentation describes.
                                        @else
                                            set
                                            @foreach ($source['variables'] as $variable)
                                                <span class="dos-code">{{ $variable }}</span>{{ $loop->last ? '' : ($loop->remaining > 1 ? ',' : ($loop->count > 2 ? ', and' : ' and')) }}
                                            @endforeach
                                            in the environment.
                                        @endif
                                        A file exported from it can be uploaded meanwhile.
                                    </p>
                                @endif
                            </div>
                            <div>{{ ($this->testSourceAction)(['source' => $source['key']]) }}</div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
