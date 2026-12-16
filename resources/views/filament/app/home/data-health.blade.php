{{--
    What the checks of the records on file found. A check that found
    nothing is left out, and the page behind the heading lists them all.
--}}
<section class="flex flex-col gap-3" aria-labelledby="data-health-heading" data-data-health>
    <div class="flex items-baseline justify-between gap-3">
        <h2 id="data-health-heading" class="font-display text-ink text-lg font-semibold">Data health</h2>
        <a class="dos-link text-sm" href="{{ $dataHealth['url'] }}">All checks</a>
    </div>

    <div class="dos-card divide-hairline flex flex-col divide-y">
        @if ($dataHealth['isChecking'])
            <p class="text-ink-soft flex items-start gap-2 p-4 text-sm" role="status" data-still-comparing>
                <x-filament::icon icon="heroicon-o-arrow-path" class="text-ink-muted mt-0.5 size-4 shrink-0" />
                <span>Still comparing the records on file for duplicates. That count may rise.</span>
            </p>
        @endif

        @forelse ($dataHealth['findings'] as $item)
            <a
                href="{{ $item['url'] }}"
                class="flex items-baseline justify-between gap-3 p-4 transition hover:bg-gray-950/[0.02] dark:hover:bg-white/[0.03]"
                data-check="{{ $item['finding']->key }}"
            >
                <span class="text-ink text-sm font-medium">{{ $item['finding']->label }}</span>
                <span class="text-ink-muted shrink-0 text-sm tabular-nums">
                    <span class="text-ink font-semibold">{{ number_format($item['finding']->count) }}</span>
                    {{ $item['unit'] }}
                </span>
            </a>
        @empty
            <p class="text-ink-muted flex items-center gap-2 p-4 text-sm">
                <x-filament::icon icon="heroicon-o-check-circle" class="text-success-600 dark:text-success-400 size-5 shrink-0" />
                <span>Every check is clear.</span>
            </p>
        @endforelse
    </div>
</section>
