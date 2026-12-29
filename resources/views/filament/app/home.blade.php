@php
    use App\Enums\Ability;
    use App\Enums\StewardshipItemType;
    use App\Filament\Pages\Settings;
    use App\Filament\Resources\Constituents\ConstituentResource;
    use App\Filament\Resources\Gifts\GiftResource;
@endphp

<x-filament-panels::page>
    @if ($gettingStarted !== null)
        <section class="dos-card @container flex flex-col gap-4 p-5" aria-labelledby="getting-started-heading" data-getting-started>
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 id="getting-started-heading" class="font-display text-ink text-lg font-semibold tracking-tight">Getting started</h2>
                    <p class="text-ink-soft text-sm">Four things most organizations do first. Take them in any order.</p>
                </div>
                {{ $this->dismissGettingStartedAction }}
            </div>

            <ul class="grid gap-3 @lg:grid-cols-2 @min-[50rem]:grid-cols-4">
                @foreach ($gettingStarted as $step)
                    <li>
                        <a href="{{ $step['url'] }}" class="ring-hairline hover:bg-rail flex h-full items-start gap-3 rounded-lg p-3 ring-1 transition-colors ring-inset">
                            @if ($step['done'])
                                <x-filament::icon icon="heroicon-s-check-circle" class="text-success-600 dark:text-success-400 mt-0.5 size-5 shrink-0" />
                            @else
                                <span class="ring-hairline mt-0.5 size-5 shrink-0 rounded-full ring-1 ring-inset" aria-hidden="true"></span>
                            @endif
                            <span class="flex flex-col gap-0.5 text-sm">
                                <span @class(['font-medium', 'text-ink' => ! $step['done'], 'text-ink-muted line-through' => $step['done']])>{{ $step['label'] }}</span>
                                <span class="text-ink-muted">{{ $step['description'] }}</span>
                                @if ($step['done'])
                                    <span class="sr-only">Done</span>
                                @endif
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- KPI strip: as many to a row as there is room for beside the assistant. --}}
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

    <div class="grid items-start gap-6 page-xl:grid-cols-5">
        {{-- Stewardship queue --}}
        <section class="flex flex-col gap-3 page-xl:col-span-3" aria-labelledby="stewardship-heading">
            <div class="flex items-baseline justify-between gap-3">
                <h2 id="stewardship-heading" class="font-display text-ink text-lg font-semibold">Stewardship queue</h2>
                <span class="text-ink-muted text-sm tabular-nums">{{ number_format($queueCount) }} {{ Str::plural('item', $queueCount) }}</span>
            </div>

            @if ($queue->isEmpty())
                <div wire:transition="stewardship-queue" class="dos-card text-ink-muted p-8 text-center text-sm">Nothing needs attention today.</div>
            @else
                <ul wire:transition="stewardship-queue" class="dos-card divide-hairline flex flex-col divide-y">
                    @foreach ($queue as $item)
                        <li wire:key="{{ $item->key }}" wire:transition class="flex gap-3 p-4">
                            <span @class([
                                'dos-tile',
                                'dos-tile-sun' => $item->type === StewardshipItemType::RecurringPlan,
                            ])>
                                <x-filament::icon
                                    :icon="$item->type === StewardshipItemType::RecurringPlan ? 'heroicon-o-arrow-path' : 'heroicon-o-clipboard-document-check'"
                                    class="size-5"
                                />
                            </span>

                            <div class="flex min-w-0 flex-1 flex-col gap-1">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                                    <p class="text-ink text-sm font-semibold">
                                        {{ $item->heading }}
                                        @if ($item->plan)
                                            <span class="text-ink-muted font-normal tabular-nums">· {{ $money->format($item->plan->amount_cents, $item->plan->currency) }}</span>
                                        @endif
                                    </p>

                                    @if ($item->type === StewardshipItemType::Task)
                                        <span @class([
                                            'text-xs tabular-nums',
                                            'text-warning-700 dark:text-warning-400 font-medium' => $item->isOverdue,
                                            'text-ink-muted' => ! $item->isOverdue,
                                        ])>
                                            {{ $item->dueOn === null ? 'No due date' : ($item->isOverdue ? 'Overdue · ' : 'Due ').$item->dueOn->format('M j') }}
                                        </span>
                                    @elseif ($item->plan)
                                        <x-filament::badge :color="$item->plan->status->getColor()" size="sm">{{ $item->plan->status->getLabel() }}</x-filament::badge>
                                    @endif
                                </div>

                                <p class="text-ink-muted text-sm">
                                    @if ($item->constituent)
                                        <x-optional-link
                                            :href="$canOpenPeople ? ConstituentResource::getUrl('view', ['record' => $item->constituent]) : null"
                                            as="span"
                                            linked="dos-link"
                                        >{{ $item->constituent->display_name }}</x-optional-link>
                                    @endif
                                    @if ($item->detail)
                                        <span>{{ $item->constituent ? '· ' : '' }}{{ $item->detail }}</span>
                                    @endif
                                </p>

                                @if ($canOpenPeople)
                                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 pt-1">
                                        @can(Ability::ManageConstituents)
                                            @if ($item->task)
                                                {{ ($this->completeTaskAction)(['task' => $item->task->id]) }}
                                            @endif

                                            @if ($item->constituent)
                                                {{ ($this->logOutreachAction)(['constituent' => $item->constituent->id, 'subject' => $item->heading]) }}
                                            @endif
                                        @endcan

                                        @if ($item->constituent)
                                            <x-filament::link
                                                :href="ConstituentResource::getUrl('view', ['record' => $item->constituent])"
                                                color="gray"
                                                size="sm"
                                                icon="heroicon-o-user"
                                            >
                                                Open profile
                                            </x-filament::link>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>

                @if ($queueMore > 0)
                    <div class="flex justify-center">
                        <x-filament::link tag="button" wire:click="showMoreOfQueue" color="gray" size="sm" icon="heroicon-o-chevron-down">
                            Show {{ $queueMore }} more
                        </x-filament::link>
                    </div>
                @endif
            @endif
        </section>

        <div class="flex flex-col gap-6 page-xl:col-span-2">
        @if ($canSeeCues)
            <livewire:stewardship-cues />
        @endif

        {{-- Recent gifts --}}
        <section class="flex flex-col gap-3" aria-labelledby="recent-gifts-heading">
            <div class="flex items-baseline justify-between gap-3">
                <h2 id="recent-gifts-heading" class="font-display text-ink text-lg font-semibold">Recent gifts</h2>
                @can(Ability::ManageGifts)
                    <a class="dos-link text-sm" href="{{ GiftResource::getUrl() }}">All gifts</a>
                @endcan
            </div>

            @if ($recentGifts->isEmpty())
                <div class="dos-card text-ink-muted p-8 text-center text-sm">No gifts have been posted yet.</div>
            @else
                <ul class="dos-card divide-hairline flex flex-col divide-y">
                    @foreach ($recentGifts as $gift)
                        <li wire:key="gift-{{ $gift->id }}">
                            <x-optional-link
                                :href="$canOpenGifts ? GiftResource::getUrl('view', ['record' => $gift]) : null"
                                linked="transition hover:bg-gray-950/[0.02] dark:hover:bg-white/[0.03]"
                                class="flex flex-col gap-1.5 p-4"
                            >
                                <div class="flex items-baseline justify-between gap-3">
                                    <span class="text-ink truncate text-sm font-semibold">{{ $gift->donor->display_name }}</span>
                                    <span class="text-ink shrink-0 text-sm font-semibold tabular-nums">{{ $money->format($gift->amount_cents, $gift->currency) }}</span>
                                </div>

                                <div class="flex flex-wrap items-center gap-1.5">
                                    @foreach ($gift->designations as $designation)
                                        <span class="dos-pill min-w-0 whitespace-normal">{{ $designation->fund->name }}@if ($designation->campaign) · {{ $designation->campaign->name }}@endif</span>
                                    @endforeach
                                </div>

                                <div class="text-ink-muted flex flex-wrap items-center justify-between gap-x-3 text-xs">
                                    <span>
                                        Hard credit
                                        @if ($gift->softCredits->isNotEmpty())
                                            <span class="text-info-600 dark:text-info-400">· Soft credit to {{ $gift->softCredits->map(fn ($credit) => $credit->constituent->display_name)->join(', ') }}</span>
                                        @endif
                                    </span>
                                    <time class="tabular-nums" datetime="{{ $gift->gift_date->toDateString() }}">{{ $gift->gift_date->format('M j, Y') }}</time>
                                </div>
                            </x-optional-link>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @if ($canSeeDataHealth)
            <livewire:data-health-summary />
        @endif
        </div>
    </div>

    {{-- What enabled extensions add --}}
    @if ($extensionWidgets !== [])
        <div {{ (new \Illuminate\View\ComponentAttributeBag)->grid(['lg' => 2])->class(['fi-wi']) }} data-extension-widgets>
            @foreach ($extensionWidgets as $widget)
                {{ $widget }}
            @endforeach
        </div>
    @endif
</x-filament-panels::page>
