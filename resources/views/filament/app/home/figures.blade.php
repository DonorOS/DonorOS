{{--
    Home's key figures: the year's revenue against the goal, retention,
    sustainers, and gifts to acknowledge. As many to a row as there is room
    for beside the assistant.
--}}
@php
    use App\Enums\Ability;
    use App\Filament\Pages\Settings;
@endphp

<section class="@container" aria-label="Key figures">
    <div class="grid gap-4 @lg:grid-cols-2 @min-[52rem]:grid-cols-4">
    <article class="dos-card flex flex-col gap-3 p-5">
        <h2 class="dos-eyebrow">{{ $kpis->yearLabel }} revenue</h2>
        <p class="dos-figure text-3xl">{{ $money->formatCompact($kpis->raisedCents, $kpis->currency) }}</p>

        @if ($kpis->goalCents !== null)
            <div class="flex flex-col gap-1.5">
                <x-meter :percent="$kpis->goalPercent" label="Progress toward the annual goal" />
                <p class="text-ink-muted text-xs tabular-nums">
                    {{ $kpis->goalPercent }}% of the {{ $money->formatCompact($kpis->goalCents, $kpis->currency) }} goal
                </p>
            </div>
        @else
            <p class="text-ink-muted text-xs">
                @can(Ability::ManageSettings)
                    <a class="dos-link" href="{{ Settings::getUrl() }}">Set an annual goal</a> to track progress.
                @else
                    No annual goal has been set.
                @endcan
            </p>
        @endif
    </article>

    <article class="dos-card flex flex-col gap-3 p-5">
        <h2 class="dos-eyebrow">Donor retention</h2>
        <p class="dos-figure text-3xl">{{ $kpis->retentionPercent === null ? '—' : $kpis->retentionPercent.'%' }}</p>
        <p class="text-ink-muted text-xs tabular-nums">
            @if ($kpis->previousDonors > 0)
                {{ number_format($kpis->retainedDonors) }} of last year's {{ number_format($kpis->previousDonors) }} donors have given again
            @else
                No donors last year to compare with
            @endif
        </p>
    </article>

    <article class="dos-card flex flex-col gap-3 p-5">
        <h2 class="dos-eyebrow">Monthly sustainers</h2>
        <p class="dos-figure text-3xl">{{ number_format($kpis->sustainerCount) }}</p>
        <p class="text-ink-muted text-xs tabular-nums">
            {{ $money->format($kpis->sustainerMonthlyCents, $kpis->currency) }} each month
        </p>
    </article>

    <x-optional-link :href="$unacknowledgedUrl" as="article" linked="hover:ring-primary-600/40 transition" class="dos-card flex flex-col gap-3 p-5">
        <h2 class="dos-eyebrow">Unacknowledged gifts</h2>
        <p class="dos-figure text-3xl">{{ number_format($kpis->unacknowledgedCount) }}</p>
        <p @class([
            'text-xs',
            'text-primary-600 dark:text-primary-400 font-medium' => $unacknowledgedUrl !== null,
            'text-ink-muted' => $unacknowledgedUrl === null,
        ])>
            {{ match (true) {
                $kpis->unacknowledgedCount === 0 => 'Every gift has been thanked',
                $unacknowledgedUrl === null => 'Waiting to be thanked',
                default => 'Review the queue →',
            } }}
        </p>
    </x-optional-link>
    </div>
</section>
