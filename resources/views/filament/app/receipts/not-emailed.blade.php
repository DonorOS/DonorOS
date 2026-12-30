<ul class="divide-hairline flex flex-col divide-y text-sm" data-receipts-not-emailed>
    @foreach ($receipts as $receipt)
        <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2 first:pt-0 last:pb-0">
            <span class="flex flex-wrap items-baseline gap-x-2">
                <span class="dos-code text-ink font-medium">No. {{ $receipt['number'] }}</span>
                @if ($receipt['url'] !== null)
                    <a href="{{ $receipt['url'] }}" class="dos-link">{{ $receipt['name'] }}</a>
                @else
                    <span class="text-ink">{{ $receipt['name'] }}</span>
                @endif
                <span class="text-ink-muted tabular-nums">{{ $receipt['failedOn'] }}</span>
            </span>
            <a href="{{ $receipt['pdf'] }}" class="dos-link">Download PDF</a>
        </li>
    @endforeach
</ul>

@if ($more > 0)
    <p class="text-ink-muted mt-3 text-sm">And {{ number_format($more) }} more, listed here once these have been sent again.</p>
@endif
