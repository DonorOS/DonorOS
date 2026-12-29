@php
    use App\Enums\ImportMigrationStatus;
@endphp

<x-filament-panels::page>
    <div
        class="flex flex-col gap-6"
        @if ($migration->status->isWorking() && ! $migration->hasStopped()) wire:poll.2s @endif
        data-migration-status="{{ $migration->status->value }}"
    >
        @if ($migration->status !== ImportMigrationStatus::Canceled)
            <ol class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm" aria-label="Steps of a migration">
                @foreach ($steps as $number => $name)
                    <li
                        @class([
                            'flex items-center gap-2',
                            'text-ink font-medium' => $number === $step,
                            'text-ink-soft' => $number < $step,
                            'text-ink-muted' => $number > $step,
                        ])
                        @if ($number === $step) aria-current="step" @endif
                    >
                        <span
                            @class([
                                'flex size-6 items-center justify-center rounded-full text-xs font-semibold tabular-nums',
                                'bg-primary-600 text-white dark:bg-primary-500' => $number === $step,
                                'bg-success-600/15 text-success-700 dark:text-success-400' => $number < $step,
                                'ring-hairline ring-1 ring-inset' => $number > $step,
                            ])
                        >{{ $number }}</span>
                        {{ $name }}
                    </li>
                @endforeach
            </ol>
        @endif

        @if ($stoppedReason !== null)
            <div class="dos-card border-warning-500 flex flex-col gap-1 border-l-4 p-4 text-sm" role="status" data-migration-notice>
                <p class="text-ink font-medium">
                    {{ $migration->status === ImportMigrationStatus::Failed ? 'The import stopped' : 'The migration stopped' }}
                </p>
                <p class="text-ink-soft">{{ $stoppedReason }}</p>
                <div class="mt-2 flex flex-wrap items-center gap-3">
                    {{ $this->carryOnAction }}
                    @if ($this->discardAction->isVisible())
                        {{ $this->discardAction }}
                    @endif
                </div>
            </div>
        @endif

        @if ($figures !== [])
            <div class="grid gap-4 page-lg:grid-cols-3" data-migration-figures>
                @foreach ($figures as $figure)
                    <section class="dos-card flex flex-col gap-1 p-5">
                        <h2 class="dos-eyebrow">{{ $figure['label'] }}</h2>
                        <p class="dos-figure text-2xl">{{ $figure['value'] }}</p>
                        <p class="text-ink-soft text-sm">{{ $figure['note'] }}</p>
                    </section>
                @endforeach
            </div>
        @endif

        @switch($migration->status)
            @case(ImportMigrationStatus::Checking)
                @if ($stoppedReason === null)
                    <section class="dos-card flex max-w-3xl flex-col gap-3 p-5 text-sm" aria-live="polite">
                        <h2 class="font-display text-ink text-lg font-semibold tracking-tight">Reading and checking the records of {{ $source }}</h2>
                        <p class="text-ink-soft">
                            Each kind is read and then checked, in the order below, so that a gift finds its donor, its fund, and its campaign
                            among the rows before it.
                        </p>
                        <p class="text-ink-muted">Nothing is saved to your records meanwhile. You can leave this page and come back.</p>
                        <div>{{ $this->discardAction }}</div>
                    </section>
                @endif
                @break

            @case(ImportMigrationStatus::Ready)
                <section class="dos-card flex max-w-3xl flex-col gap-4 p-5 text-sm" data-migration-review>
                    @if ($report->importable === 0)
                        <h2 class="font-display text-ink text-lg font-semibold tracking-tight">No row can be imported yet</h2>
                        <p class="text-ink-soft">
                            Every row has a problem. Open a kind below to see the reasons. Correct the records in {{ $source }},
                            discard this migration, and start it again.
                        </p>
                    @else
                        <h2 class="font-display text-ink text-lg font-semibold tracking-tight">Ready to import</h2>
                        <p class="text-ink-soft">
                            This is what the migration would do. Nothing has been saved to your records yet.
                            A record that is on file under the same ID from {{ $source }} is never brought in twice.
                        </p>

                        @if ($report->moreContactDetails > 0)
                            <p class="text-ink-soft" data-migration-more-contact-details>
                                {{ number_format($report->moreContactDetails) }} {{ $report->moreContactDetails === 1 ? 'constituent has' : 'constituents have' }}
                                more than one email address or phone number in {{ $source }}.
                                DonorOS keeps one of each for a constituent, so one is brought over and the others are left behind.
                            </p>
                        @endif

                        @if ($report->unstatedHouseholdRoles > 0)
                            <p class="text-ink-soft" data-migration-unstated-roles>
                                {{ number_format($report->unstatedHouseholdRoles) }} {{ $report->unstatedHouseholdRoles === 1 ? 'household has' : 'households have' }}
                                someone whose role in it {{ $source }} does not give. They come in as another member, and a joint statement
                                names only the primary member and their spouse. After the import, Data Health lists the people whose role is still to be set.
                            </p>
                        @endif

                        @if ($report->affiliationsLeftOut > 0)
                            <p class="text-ink-soft" data-migration-affiliations-left-out>
                                {{ number_format($report->affiliationsLeftOut) }} {{ $report->affiliationsLeftOut === 1 ? 'person names' : 'people name' }}
                                an organization that is not among these records. They come in without it.
                            </p>
                        @endif

                        @if ($report->leftOut !== [])
                            <p class="text-ink-soft" data-migration-left-out>
                                Some records in {{ $source }} were read and are not brought over:
                                @foreach ($report->leftOut as $what => $count)
                                    {{ $what }} (<span class="text-ink font-medium tabular-nums">{{ number_format($count) }}</span>){{ $loop->last ? '.' : ($loop->remaining === 1 ? ' and' : ',') }}
                                @endforeach
                                Only their number is kept. The guide of the extension that reads {{ $source }} says why each kind is left out.
                            </p>
                        @endif

                        @if ($report->lookAlikes > 0)
                            <p class="text-ink-soft" data-migration-look-alikes>
                                {{ number_format($report->lookAlikes) }} {{ $report->lookAlikes === 1 ? 'constituent looks' : 'constituents look' }} like someone on file.
                                A migration never folds two people into one on a resemblance: each comes in as a record of its own,
                                and you compare and merge them afterwards under likely duplicates.
                            </p>
                        @endif

                        @if ($report->listeners !== null)
                            @php($several = count($report->listeners->extensions) > 1)
                            <div class="border-warning-500 flex flex-col gap-1 border-l-4 py-1 pl-4" role="note" data-migration-listeners>
                                <p class="text-ink font-medium">{{ \Illuminate\Support\Arr::join($report->listeners->extensions, ', ', ' and ') }} {{ $several ? 'act' : 'acts' }} on every record of these kinds</p>
                                <p class="text-ink-soft">
                                    An imported record is recorded as any other is, so this migration tells {{ $several ? 'them' : 'it' }}
                                    of up to {{ number_format($report->listeners->records) }} {{ $report->listeners->records === 1 ? 'record' : 'records' }}, one at a time.
                                    If {{ $several ? 'they' : 'it' }} should not act on records from the past,
                                    turn {{ $several ? 'them' : 'it' }} off before you import, and on again afterwards.
                                </p>
                            </div>
                        @endif

                        @if ($report->issues > 0)
                            <p class="text-ink-soft">
                                {{ number_format($report->issues) }} {{ $report->issues === 1 ? 'row needs' : 'rows need' }} attention and will be left out.
                                Open a kind below to see them, and to download them with their reasons.
                            </p>
                        @endif
                    @endif

                    <div class="flex flex-wrap items-center gap-3">
                        @if ($report->importable > 0)
                            {{ $this->importAction }}
                        @endif
                        {{ $this->discardAction }}
                    </div>
                </section>
                @break

            @case(ImportMigrationStatus::Importing)
                <section class="dos-card flex max-w-3xl flex-col gap-2 p-5 text-sm" aria-live="polite">
                    <h2 class="font-display text-ink text-lg font-semibold tracking-tight">Importing</h2>
                    <p class="text-ink-soft">Each kind is imported in the order below, and each row is saved as it is imported.</p>
                    <p class="text-ink-muted">You can leave this page and come back.</p>
                </section>
                @break

            @case(ImportMigrationStatus::Finished)
                <section class="dos-card flex max-w-3xl flex-col gap-3 p-5 text-sm" data-migration-finished>
                    <h2 class="font-display text-ink text-lg font-semibold tracking-tight">The migration has finished</h2>
                    <p class="text-ink-soft">
                        @if ($report->notImported > 0)
                            {{ number_format($report->notImported) }} {{ $report->notImported === 1 ? 'row was' : 'rows were' }} not imported.
                            Open a kind below to download them with their reasons. Once they are corrected in {{ $source }},
                            a new migration brings in what is missing and passes over everything that is on file.
                        @else
                            Every row was imported or was already on file.
                        @endif
                    </p>
                    <div class="flex flex-wrap items-center gap-3">
                        @if ($bringsConstituents && $duplicatesUrl !== null)
                            <x-filament::button tag="a" color="gray" :href="$duplicatesUrl">Review likely duplicates</x-filament::button>
                        @endif
                        <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\Imports::getUrl()">Back to imports</x-filament::button>
                    </div>
                </section>
                @break

            @case(ImportMigrationStatus::Canceled)
                <section class="dos-card flex max-w-3xl flex-col gap-2 p-5 text-sm">
                    <h2 class="font-display text-ink text-lg font-semibold tracking-tight">This migration was discarded</h2>
                    <p class="text-ink-soft">Nothing that was read was saved to your records. Start a migration again from Imports to read the records once more.</p>
                    <div><a href="{{ \App\Filament\Pages\Imports::getUrl() }}" class="dos-link">Back to imports</a></div>
                </section>
                @break
        @endswitch

        <section class="flex flex-col gap-3" aria-labelledby="migration-kinds-heading">
            <h2 id="migration-kinds-heading" class="dos-eyebrow">Kinds of record, in order</h2>
            <div class="dos-card overflow-x-auto">
                <table class="w-full text-sm" data-migration-kinds>
                    <thead>
                        <tr class="border-hairline border-b text-left">
                            <th class="dos-eyebrow px-4 py-3 font-medium">Kind</th>
                            <th class="dos-eyebrow px-4 py-3 font-medium">Where it stands</th>
                            <th class="dos-eyebrow px-4 py-3 text-right font-medium">Rows</th>
                            @foreach ($importHasBegun ? ['Imported', 'Skipped', 'Not imported'] : ['New', 'Already on file', 'Need attention'] as $heading)
                                <th class="dos-eyebrow px-4 py-3 text-right font-medium">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-hairline divide-y">
                        @foreach ($kinds as $kind)
                            <tr class="align-top" data-migration-kind="{{ $kind['state'] }}">
                                <td class="px-4 py-3">
                                    <a href="{{ $kind['url'] }}" class="dos-link font-medium">{{ $kind['label'] }}</a>
                                    @if ($kind['note'] !== null)
                                        <span class="text-ink-soft mt-0.5 block tabular-nums">{{ $kind['note'] }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-col gap-1.5">
                                        <div class="w-max">
                                            <x-filament::badge :color="$kind['color']">{{ $kind['status'] }}</x-filament::badge>
                                        </div>
                                        @if ($kind['progress'] !== null && in_array($kind['state'], ['reading', 'checking', 'importing'], true))
                                            @if ($kind['progress']['total'] !== null)
                                                <div class="dos-meter w-40" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $kind['progress']['percent'] }}">
                                                    <div class="dos-meter-fill" style="width: {{ $kind['progress']['percent'] }}%"></div>
                                                </div>
                                            @endif
                                            <span class="text-ink-muted tabular-nums">
                                                {{ number_format($kind['progress']['done']) }}
                                                @if ($kind['progress']['total'] !== null) of {{ number_format($kind['progress']['total']) }} @endif
                                                rows
                                            </span>
                                        @endif
                                    </div>
                                </td>
                                <td class="text-ink-soft px-4 py-3 text-right tabular-nums">{{ $kind['rows'] === null ? '–' : number_format($kind['rows']) }}</td>
                                @foreach ($kind['counts'] as $count)
                                    <td class="text-ink px-4 py-3 text-right tabular-nums">{{ $count === null ? '–' : number_format($count) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="text-ink-muted text-sm">Open a kind to see its rows, each with what the check found or what the import did.</p>
        </section>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
