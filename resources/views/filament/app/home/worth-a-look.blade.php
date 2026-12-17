{{--
    The stewardship cues that concern someone today. Each is a live count
    with the pinned view behind it, and says what takes a donor off it.
    With none waiting, nothing is shown.
--}}
<div class="contents">
    @if ($cues !== [])
    <section class="flex flex-col gap-3" aria-labelledby="cues-heading" data-cues>
        <h2 id="cues-heading" class="font-display text-ink text-lg font-semibold">Worth a look</h2>

        <ul class="dos-card divide-hairline flex flex-col divide-y">
            @foreach ($cues as $item)
                <li>
                    <a
                        href="{{ $item['url'] }}"
                        class="flex items-start gap-3 p-4 transition hover:bg-gray-950/[0.02] dark:hover:bg-white/[0.03]"
                        data-cue="{{ $item['cue']->key }}"
                    >
                        <span class="flex min-w-0 flex-1 flex-col gap-1">
                            <span class="text-ink text-sm font-semibold tabular-nums">{{ $item['cue']->sentence }}</span>
                            <span class="text-ink-muted text-sm">{{ $item['cue']->clearedBy }}</span>
                        </span>
                        <x-filament::icon icon="heroicon-m-chevron-right" class="text-ink-muted mt-0.5 size-4 shrink-0" />
                    </a>
                </li>
            @endforeach
        </ul>
    </section>
    @endif
</div>
