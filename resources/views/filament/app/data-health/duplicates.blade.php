@php
    use App\Filament\Pages\Duplicates;
    use App\Filament\Resources\Constituents\ConstituentResource;
@endphp

<x-filament-panels::page>
    <div class="flex max-w-5xl flex-col gap-6">
        <div class="flex flex-wrap items-center gap-1" role="tablist" aria-label="Duplicates">
            @foreach ($tabs as $key => $option)
                <button
                    type="button"
                    role="tab"
                    wire:click="showTab('{{ $key }}')"
                    aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                    data-tab="{{ $key }}"
                    @class([
                        'flex items-center gap-1.5 rounded-md px-2.5 py-1 text-sm font-medium transition',
                        'bg-primary-600/8 text-primary-700 dark:text-primary-300 dark:bg-white/8' => $tab === $key,
                        'text-ink-muted hover:text-ink' => $tab !== $key,
                    ])
                >
                    {{ $option['label'] }}
                    <span class="tabular-nums opacity-70" data-count>{{ number_format($option['count']) }}</span>
                </button>
            @endforeach
        </div>

        @unless ($isBuilt)
            <p class="dos-card text-ink-soft flex items-start gap-3 p-4 text-sm" role="status" data-still-comparing wire:poll.15s>
                <x-filament::icon icon="heroicon-o-arrow-path" class="text-ink-muted mt-0.5 size-4 shrink-0" />
                <span>DonorOS is still comparing the records on file. The pairs found so far are listed here, and more may follow.</span>
            </p>
        @endunless

        @if ($confidence !== null)
            <p class="text-ink-muted text-sm">{{ $confidence->description() }}</p>

            @forelse ($shown as $pair)
                <article class="dos-card flex flex-col gap-4 p-5" data-pair="{{ $pair->first->constituent->id }}-{{ $pair->second->constituent->id }}" wire:key="pair-{{ $pair->first->constituent->id }}-{{ $pair->second->constituent->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <ul class="flex flex-wrap gap-1.5" aria-label="What the two share">
                            @foreach ($pair->reasons as $reason)
                                <li class="dos-pill">{{ $reason }}</li>
                            @endforeach
                        </ul>

                        @if ($canManage)
                            <div class="flex flex-wrap items-center gap-2">
                                {{ ($this->dismissAction)(['first' => $pair->first->constituent->id, 'second' => $pair->second->constituent->id]) }}
                                {{ ($this->mergeAction)(['first' => $pair->first->constituent->id, 'second' => $pair->second->constituent->id]) }}
                            </div>
                        @endif
                    </div>

                    <div class="grid gap-4 md:grid-cols-2">
                        @foreach ([$pair->first, $pair->second] as $record)
                            <div class="ring-hairline flex flex-col gap-3 rounded-lg p-4 ring-1" data-record="{{ $record->constituent->id }}">
                                <div>
                                    <a href="{{ ConstituentResource::getUrl('view', ['record' => $record->constituent]) }}" class="dos-link font-semibold">{{ $record->constituent->display_name }}</a>
                                    <p class="text-ink-muted text-xs">
                                        Record {{ $record->constituent->id }}
                                        @if ($record->constituent->household !== null)
                                            · {{ $record->constituent->household->name }}
                                        @endif
                                        @if ($record->constituent->created_at !== null)
                                            · added {{ $record->constituent->created_at->format('M j, Y') }}
                                        @endif
                                    </p>
                                </div>

                                <dl class="grid grid-cols-[4.5rem_1fr] gap-x-3 gap-y-1.5 text-sm">
                                    <dt class="text-ink-muted">Email</dt>
                                    <dd class="text-ink break-words">{{ $record->emails === [] ? 'None' : implode(', ', $record->emails) }}</dd>

                                    <dt class="text-ink-muted">Phone</dt>
                                    <dd class="text-ink tabular-nums">{{ $record->phones === [] ? 'None' : implode(', ', $record->phones) }}</dd>

                                    <dt class="text-ink-muted">Address</dt>
                                    <dd class="text-ink">{{ $record->addressLines === [] ? 'None' : implode(', ', $record->addressLines) }}</dd>

                                    <dt class="text-ink-muted">Giving</dt>
                                    <dd class="text-ink tabular-nums">
                                        @if ($record->lastGiftOn === null)
                                            No gifts
                                        @else
                                            {{ $money->format($record->lifetimeCents, $currency) }} lifetime · last {{ $record->lastGiftOn->format('M j, Y') }}
                                        @endif
                                    </dd>
                                </dl>
                            </div>
                        @endforeach
                    </div>
                </article>
            @empty
                <div class="dos-card flex flex-col items-center gap-1 p-10 text-center" data-empty>
                    <p class="text-ink font-semibold">No {{ strtolower($confidence->getLabel()) }} duplicates to review</p>
                    <p class="text-ink-muted text-sm">Pairs appear here as records are added, imported, or changed.</p>
                </div>
            @endforelse

            @include('filament.app.data-health.pager', ['noun' => 'pairs'])
        @else
            <p class="text-ink-muted text-sm">Pairs that were compared and found to be different records. Review one again to return it to the list.</p>

            @if ($shown->isEmpty())
                <div class="dos-card flex flex-col items-center gap-1 p-10 text-center" data-empty>
                    <p class="text-ink font-semibold">Nothing has been set aside</p>
                    <p class="text-ink-muted text-sm">A pair marked "Not a duplicate" is kept here.</p>
                </div>
            @else
                <ul class="dos-card divide-hairline flex flex-col divide-y">
                    @foreach ($shown as $dismissal)
                        <li class="flex flex-wrap items-center justify-between gap-3 p-4" data-dismissal="{{ $dismissal->id }}" wire:key="dismissal-{{ $dismissal->id }}">
                            <div class="text-sm">
                                <p class="text-ink">
                                    <a href="{{ ConstituentResource::getUrl('view', ['record' => $dismissal->constituent]) }}" class="dos-link font-medium">{{ $dismissal->constituent->display_name }}</a>
                                    and
                                    <a href="{{ ConstituentResource::getUrl('view', ['record' => $dismissal->otherConstituent]) }}" class="dos-link font-medium">{{ $dismissal->otherConstituent->display_name }}</a>
                                </p>
                                <p class="text-ink-muted text-xs">
                                    {{ implode(' ', array_filter(['Set aside', $dismissal->created_at?->format('M j, Y'), $dismissal->dismissedBy === null ? null : "by {$dismissal->dismissedBy->name}"])) }}
                                </p>
                            </div>

                            @if ($canManage)
                                {{ ($this->reviewAgainAction)(['dismissal' => $dismissal->id]) }}
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            @include('filament.app.data-health.pager', ['noun' => 'pairs'])
        @endif
    </div>
</x-filament-panels::page>
