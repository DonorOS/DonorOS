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
                @foreach ($checks as $check)
                    <li>
                        <a href="{{ $check['url'] }}" class="dos-card hover:ring-primary-600/40 flex h-full flex-col gap-3 p-5 transition" data-check="{{ $check['key'] }}">
                            <div class="flex items-start justify-between gap-3">
                                <h2 class="font-display text-ink text-base font-semibold">{{ $check['label'] }}</h2>

                                <livewire:data-health-count :check="$check['key']" :wire:key="'count-'.$check['key']" />
                            </div>

                            <p class="text-ink-muted text-sm">{{ $check['description'] }}</p>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</x-filament-panels::page>
