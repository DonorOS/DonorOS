<x-filament-panels::page>
    @if ($selected !== null)
        {{ $this->table }}
    @else
        <div class="flex flex-col gap-6">
            @if ($isChecking)
                <p class="dos-card text-ink-soft flex max-w-3xl items-start gap-3 p-4 text-sm" role="status" data-still-comparing wire:poll.15s>
                    <x-filament::icon icon="heroicon-o-arrow-path" class="text-ink-muted mt-0.5 size-4 shrink-0" />
                    <span>DonorOS is still comparing the records on file for duplicates. The other checks are complete, and that count may rise.</span>
                </p>
            @endif

            <ul class="grid gap-4 sm:grid-cols-2 page-xl:grid-cols-3">
                @foreach ($findings as $item)
                    <li>
                        <a href="{{ $item['url'] }}" class="dos-card hover:ring-primary-600/40 flex h-full flex-col gap-3 p-5 transition" data-check="{{ $item['finding']->key }}">
                            <div class="flex items-start justify-between gap-3">
                                <h2 class="font-display text-ink text-base font-semibold">{{ $item['finding']->label }}</h2>

                                @if ($item['finding']->count === 0)
                                    <span class="text-success-700 dark:text-success-400 flex items-center gap-1 text-sm font-medium" data-count="0">
                                        <x-filament::icon icon="heroicon-o-check-circle" class="size-5" />
                                        None
                                    </span>
                                @else
                                    <span class="flex flex-col items-end" data-count="{{ $item['finding']->count }}">
                                        <span class="dos-figure text-2xl">{{ number_format($item['finding']->count) }}</span>
                                        <span class="text-ink-muted text-xs">{{ $item['unit'] }}</span>
                                    </span>
                                @endif
                            </div>

                            <p class="text-ink-muted text-sm">{{ $item['finding']->description }}</p>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</x-filament-panels::page>
