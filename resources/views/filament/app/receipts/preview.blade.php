<div class="flex flex-col gap-3">
    @if (! $ready)
        @include('filament.app.receipts.readiness')
    @endif

    @if ($html === null)
        <div class="dos-card text-ink-soft px-4 py-8 text-center text-sm" data-receipt-problem>{{ $problem }}</div>
    @else
        <iframe
            srcdoc="{{ $html }}"
            sandbox=""
            title="Receipt preview"
            class="ring-hairline h-[34rem] w-full rounded-xl bg-white ring-1"
        ></iframe>
    @endif
</div>
