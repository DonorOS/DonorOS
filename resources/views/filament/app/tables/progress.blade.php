{{-- A goal progress bar for a table cell. The state is a whole percentage, or null when there is no goal. --}}
<div class="flex min-w-32 items-center gap-2 px-3 py-4">
    @if ($getState() === null)
        <span class="text-ink-muted text-sm">—</span>
    @else
        <x-meter :percent="$getState()" label="Raised toward goal" />
        <span class="text-ink-muted w-10 shrink-0 text-end text-xs tabular-nums">{{ $getState() }}%</span>
    @endif
</div>
