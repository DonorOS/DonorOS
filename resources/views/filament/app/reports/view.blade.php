<x-filament-panels::page>
    <div class="flex flex-col gap-3">
        {{-- The view is counted once the page is drawn, so the rows do not wait for it. --}}
        <p class="text-ink-muted text-sm tabular-nums" data-view-count>
            <livewire:view-count :view="$this::class" :in-line="true" /> in this view
        </p>

        {{ $this->table }}
    </div>
</x-filament-panels::page>
