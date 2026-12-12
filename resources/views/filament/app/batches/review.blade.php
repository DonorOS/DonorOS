@php
    $currency = $summary->currency;
@endphp

<div class="flex flex-col gap-4 text-sm" data-batch-review>
    <dl class="grid grid-cols-2 gap-x-8 gap-y-3 tabular-nums">
        <div>
            <dt class="dos-eyebrow">Gifts</dt>
            <dd class="dos-figure text-xl">
                {{ number_format($summary->count) }}
                @if ($summary->expectedCount !== null)
                    <span class="text-ink-muted text-sm font-normal">of {{ number_format($summary->expectedCount) }} expected</span>
                @endif
            </dd>
        </div>
        <div>
            <dt class="dos-eyebrow">Total</dt>
            <dd class="dos-figure text-xl">
                {{ $money->format($summary->totalCents, $currency) }}
                @if ($summary->expectedTotalCents !== null)
                    <span class="text-ink-muted text-sm font-normal">of {{ $money->format($summary->expectedTotalCents, $currency) }} expected</span>
                @endif
            </dd>
        </div>
    </dl>

    @if ($summary->isBalanced)
        <p class="dos-card text-success-700 dark:text-success-400 px-3 py-2 font-medium">Balanced. The count and the total match the control totals.</p>
    @elseif ($summary->hasVariance)
        <div class="dos-card ring-warning-600/30 dark:ring-warning-400/30 px-3 py-2">
            <p class="text-warning-700 dark:text-warning-400 font-medium">This batch differs from its control totals</p>
            <ul class="text-ink-soft mt-1 tabular-nums">
                @if (($summary->totalDifferenceCents ?? 0) !== 0)
                    <li>The total is {{ $money->format(abs($summary->totalDifferenceCents), $currency) }} {{ $summary->totalDifferenceCents < 0 ? 'under' : 'over' }} the control total.</li>
                @endif
                @if (($summary->countDifference ?? 0) !== 0)
                    <li>There {{ abs($summary->countDifference) === 1 ? 'is 1 gift' : 'are '.number_format(abs($summary->countDifference)).' gifts' }} {{ $summary->countDifference < 0 ? 'fewer' : 'more' }} than expected.</li>
                @endif
            </ul>
        </div>
    @else
        <p class="text-ink-muted">No control totals were set for this batch.</p>
    @endif

    @if ($summary->duplicateGiftIds !== [])
        <p class="text-warning-700 dark:text-warning-400">{{ count($summary->duplicateGiftIds) }} gifts share a donor and a check number with another gift in this batch. Check that none was entered twice.</p>
    @endif

    @if ($summary->funds !== [])
        <table class="w-full tabular-nums">
            <thead>
                <tr class="border-hairline border-b text-left">
                    <th class="dos-eyebrow py-1.5 font-medium">Fund</th>
                    <th class="dos-eyebrow py-1.5 text-right font-medium">Gifts</th>
                    <th class="dos-eyebrow py-1.5 text-right font-medium">Amount</th>
                </tr>
            </thead>
            <tbody class="divide-hairline divide-y">
                @foreach ($summary->funds as $fund)
                    <tr>
                        <td class="text-ink py-1.5">{{ $fund->fundName }}</td>
                        <td class="text-ink-soft py-1.5 text-right">{{ number_format($fund->giftCount) }}</td>
                        <td class="text-ink py-1.5 text-right font-medium">{{ $money->format($fund->totalCents, $currency) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
