{{-- Previous and next for a list a service pages: `$shown` is its paginator. --}}
@if ($shown->lastPage() > 1)
    <nav class="flex items-center justify-between gap-3 text-sm" aria-label="Pages" data-pager>
        <p class="text-ink-muted tabular-nums">
            {{ number_format($shown->firstItem()) }} to {{ number_format($shown->lastItem()) }} of {{ number_format($shown->total()) }} {{ $noun }}
        </p>

        <div class="flex items-center gap-2">
            <x-filament::button color="gray" size="sm" wire:click="showPage({{ $shown->currentPage() - 1 }})" :disabled="$shown->onFirstPage()">Previous</x-filament::button>
            <x-filament::button color="gray" size="sm" wire:click="showPage({{ $shown->currentPage() + 1 }})" :disabled="! $shown->hasMorePages()">Next</x-filament::button>
        </div>
    </nav>
@endif
