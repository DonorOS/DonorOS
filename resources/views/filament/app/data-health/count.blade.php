{{-- What one check found: how many, or that there are none. --}}
<span class="flex shrink-0 flex-col items-end" data-count="{{ $count }}" @if ($mayRise) wire:poll.15s @endif>
    @if ($count === 0)
        <span class="text-success-700 dark:text-success-400 flex items-center gap-1 text-sm font-medium">
            <x-filament::icon icon="heroicon-o-check-circle" class="size-5" />
            None
        </span>
    @else
        <span class="dos-figure text-2xl">{{ number_format($count) }}</span>
        <span class="text-ink-muted text-xs">{{ $unit }}</span>
    @endif
</span>
