@php
    use App\Enums\ImportRunStatus;
@endphp

<x-filament-panels::page>
    <div class="flex flex-col gap-6" @if ($run->status->isWorking() && ! $run->hasStopped()) wire:poll.2s @endif data-import-status="{{ $run->status->value }}">
        @if ($run->status !== ImportRunStatus::Canceled)
            <ol class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm" aria-label="Steps of an import">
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

        @if ($migrationUrl !== null)
            <div class="dos-card flex flex-wrap items-center justify-between gap-x-6 gap-y-2 p-4 text-sm" role="note" data-import-migration>
                <p class="text-ink-soft max-w-2xl">
                    <span class="text-ink font-medium">Part of a migration.</span>
                    These rows are checked and imported in their turn with the rest of it, and it is started, carried on, or discarded as a whole.
                </p>
                <x-filament::button tag="a" color="gray" :href="$migrationUrl">Go to the migration</x-filament::button>
            </div>
        @endif

        @if ($run->failure_reason !== null)
            <div class="dos-card border-warning-500 flex flex-col gap-1 border-l-4 p-4 text-sm" role="status" data-import-notice>
                <p class="text-ink font-medium">
                    {{ match ($run->status) {
                        ImportRunStatus::Failed => 'The import stopped',
                        ImportRunStatus::Staging => 'Reading stopped',
                        default => 'The check stopped',
                    } }}
                </p>
                <p class="text-ink-soft">{{ $run->failure_reason }}</p>
                @if ($this->carryOnAction->isVisible())
                    <div class="mt-2 flex flex-wrap items-center gap-3">
                        {{ $this->carryOnAction }}
                        {{ $this->discardAction }}
                    </div>
                @endif
            </div>
        @endif

        @switch($run->status)
            @case(ImportRunStatus::Mapping)
                <form wire:submit="check" class="flex max-w-3xl flex-col gap-6">
                    {{ $this->form }}

                    <div class="flex flex-wrap items-center gap-3">
                        <x-filament::button type="submit" icon="heroicon-o-clipboard-document-check">Check the file</x-filament::button>
                        {{ $this->discardAction }}
                    </div>

                    <p class="text-ink-muted text-sm">Checking reads every row and saves nothing to your records.</p>
                </form>
                @break

            @case(ImportRunStatus::Staging)
                <section class="dos-card flex max-w-3xl flex-col gap-3 p-5" aria-live="polite" data-import-reading>
                    <h2 class="font-display text-ink text-lg font-semibold tracking-tight">Reading the records</h2>
                    @if ($reading['total'] !== null)
                        <div class="dos-meter" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $reading['percent'] }}">
                            <div class="dos-meter-fill" style="width: {{ $reading['percent'] }}%"></div>
                        </div>
                    @endif
                    <p class="text-ink-soft text-sm tabular-nums">
                        {{ number_format($reading['done']) }}
                        @if ($reading['total'] !== null) of {{ number_format($reading['total']) }} @endif
                        {{ $reading['done'] === 1 && $reading['total'] === null ? 'row' : 'rows' }} read
                    </p>
                    <p class="text-ink-muted text-sm">
                        Nothing is saved to your records while they are read. You can leave this page and come back.
                    </p>
                    @if (! $run->hasStopped() && $this->discardAction->isVisible())
                        <div>{{ $this->discardAction }}</div>
                    @endif
                </section>
                @break

            @case(ImportRunStatus::Checking)
            @case(ImportRunStatus::Importing)
                <section class="dos-card flex max-w-3xl flex-col gap-3 p-5" aria-live="polite">
                    <h2 class="font-display text-ink text-lg font-semibold tracking-tight">
                        {{ match (true) {
                            $run->status === ImportRunStatus::Importing => 'Importing',
                            $run->isFromSource() => 'Checking the rows',
                            default => 'Checking the file',
                        } }}
                    </h2>
                    <div class="dos-meter" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] }}">
                        <div class="dos-meter-fill" style="width: {{ $progress['percent'] }}%"></div>
                    </div>
                    <p class="text-ink-soft text-sm tabular-nums">
                        {{ number_format($progress['done']) }} of {{ number_format($progress['total']) }} rows
                    </p>
                    <p class="text-ink-muted text-sm">
                        @if ($run->status === ImportRunStatus::Checking)
                            Nothing is saved to your records during the check. You can leave this page and come back.
                        @else
                            Each row is saved as it is imported. You can leave this page and come back.
                        @endif
                    </p>
                </section>
                @break

            @case(ImportRunStatus::Canceled)
                <section class="dos-card flex max-w-3xl flex-col gap-2 p-5 text-sm">
                    <h2 class="font-display text-ink text-lg font-semibold tracking-tight">This import was discarded</h2>
                    <p class="text-ink-soft">
                        @if ($run->isFromSource())
                            Nothing that was read was saved to your records. Start again from Imports to read it once more.
                        @else
                            Nothing from this file was saved to your records. Upload the file again to import it.
                        @endif
                    </p>
                    <div><a href="{{ \App\Filament\Pages\Imports::getUrl() }}" class="dos-link">Back to imports</a></div>
                </section>
                @break

            @default
                <div @class(['grid gap-4', 'page-lg:grid-cols-3' => count($figures) === 3, 'sm:grid-cols-2 page-lg:grid-cols-4' => count($figures) === 4]) data-import-figures>
                    @foreach ($figures as $figure)
                        <section class="dos-card flex flex-col gap-1 p-5">
                            <h2 class="dos-eyebrow">{{ $figure['label'] }}</h2>
                            <p class="dos-figure text-2xl">{{ $figure['value'] }}</p>
                            <p class="text-ink-soft text-sm">{{ $figure['note'] }}</p>
                        </section>
                    @endforeach
                </div>

                @if ($moreContactDetails > 0)
                    <p class="dos-card text-ink-soft max-w-3xl p-4 text-sm" role="note" data-import-more-contact-details>
                        <span class="text-ink font-medium tabular-nums">{{ number_format($moreContactDetails) }}</span>
                        {{ $moreContactDetails === 1 ? 'constituent has' : 'constituents have' }} more than one email address or phone number where
                        {{ $moreContactDetails === 1 ? 'the record comes' : 'these records come' }} from.
                        DonorOS keeps one of each for a constituent, so one is imported and the others are left behind.
                    </p>
                @endif

                @if ($unstatedHouseholdRoles > 0)
                    <p class="dos-card text-ink-soft max-w-3xl p-4 text-sm" role="note" data-import-unstated-roles>
                        <span class="text-ink font-medium tabular-nums">{{ number_format($unstatedHouseholdRoles) }}</span>
                        {{ $unstatedHouseholdRoles === 1 ? 'household has' : 'households have' }} someone whose role in it is not given.
                        They come in as another member, and a joint statement names only the primary member and their spouse.
                        @if ($run->status === \App\Enums\ImportRunStatus::Ready && ! $run->isFromSource())
                            If the file can say who is a spouse or a child, add a column for it and upload the file again.
                        @endif
                        After the import, Data Health lists the people whose role is still to be set.
                    </p>
                @endif

                @if ($affiliationsLeftOut > 0)
                    <p class="dos-card text-ink-soft max-w-3xl p-4 text-sm" role="note" data-import-affiliations-left-out>
                        <span class="text-ink font-medium tabular-nums">{{ number_format($affiliationsLeftOut) }}</span>
                        {{ $affiliationsLeftOut === 1 ? 'person names' : 'people name' }} an organization that DonorOS cannot find.
                        They come in without it. An organization is found when it is on file, or on a row above its people, and when only one has its name.
                        @if ($run->status === \App\Enums\ImportRunStatus::Ready && ! $run->isFromSource())
                            To keep who belongs where, import the organizations first.
                        @endif
                    </p>
                @endif

                @if ($leftOut !== [])
                    <p class="dos-card text-ink-soft max-w-3xl p-4 text-sm" role="note" data-import-left-out>
                        Some records were read and are not brought over:
                        @foreach ($leftOut as $what => $count)
                            {{ $what }} (<span class="text-ink font-medium tabular-nums">{{ number_format($count) }}</span>){{ $loop->last ? '.' : ($loop->remaining === 1 ? ' and' : ',') }}
                        @endforeach
                        Only their number is kept. The guide of the extension that reads them says why each kind is left out.
                    </p>
                @endif

                @if ($run->status === ImportRunStatus::Ready)
                    <section class="dos-card flex max-w-3xl flex-col gap-4 p-5 text-sm">
                        @if ($migrationUrl !== null)
                            <h2 class="font-display text-ink text-lg font-semibold tracking-tight">Checked, and waiting for the migration</h2>
                            <p class="text-ink-soft" data-import-waits-for-migration>
                                @if ($run->issue_count > 0)
                                    {{ number_format($run->issue_count) }} {{ $run->issue_count === 1 ? 'row needs' : 'rows need' }} attention and will be left out.
                                    Download them with their reasons to correct them where they came from.
                                @else
                                    Every row passed the check.
                                @endif
                                A row that looks like a record on file comes in as a record of its own, and is marked below.
                            </p>
                        @elseif ($run->importableCount() === 0)
                            <h2 class="font-display text-ink text-lg font-semibold tracking-tight">No row can be imported yet</h2>
                            <p class="text-ink-soft">
                                Every row has a problem. Download the rows with their reasons, fix them, and upload the file again,
                                or change the matching if a column was read as the wrong field.
                            </p>
                        @else
                            @if ($run->match_count > 0)
                                <div class="flex flex-col gap-3">
                                    <h2 class="font-display text-ink text-lg font-semibold tracking-tight">
                                        {{ number_format($run->match_count) }} {{ $run->match_count === 1 ? 'row is' : 'rows are' }} already on file
                                    </h2>
                                    @if ($hasChoice)
                                        <p class="text-ink-soft">Choose what happens to {{ $run->match_count === 1 ? 'it' : 'them' }}. A legacy ID that is on file is never imported twice.</p>
                                        {{ $this->policyForm }}
                                    @else
                                        <p class="text-ink-soft" data-import-used-as-is>
                                            A {{ $run->type->noun() }} on file is used as it is, and nothing about it is changed.
                                            It keeps the legacy ID its row gives, so that gifts which name the ID find it.
                                        </p>
                                    @endif
                                </div>
                            @else
                                <h2 class="font-display text-ink text-lg font-semibold tracking-tight">Ready to import</h2>
                            @endif

                            @if ($lookAlikes > 0)
                                <p class="text-ink-soft" data-import-look-alikes>
                                    {{ number_format($lookAlikes) }} {{ $lookAlikes === 1 ? 'row looks' : 'rows look' }} like a record on file or an earlier row,
                                    and {{ $lookAlikes === 1 ? 'has' : 'have' }} a legacy ID of {{ $lookAlikes === 1 ? 'its' : 'their' }} own.
                                    A file numbers its records apart, so {{ $lookAlikes === 1 ? 'it comes' : 'each comes' }} in as a record of its own, and is marked below.
                                    Compare each pair after the import, and merge the two if they are one.
                                </p>
                            @endif

                            @if ($acknowledgedCount > 0)
                                <p class="text-ink-soft" data-import-acknowledged>
                                    {{ number_format($acknowledgedCount) }} {{ $acknowledgedCount === 1 ? 'gift comes' : 'gifts come' }} in as already acknowledged,
                                    and will not be added to the receipts still to send.
                                </p>
                            @endif

                            @if ($listeners !== null)
                                @php($several = count($listeners->extensions) > 1)
                                <div class="border-warning-500 flex flex-col gap-1 border-l-4 py-1 pl-4" role="note" data-import-listeners>
                                    <p class="text-ink font-medium">{{ \Illuminate\Support\Arr::join($listeners->extensions, ', ', ' and ') }} {{ $several ? 'act' : 'acts' }} on every {{ $run->type->noun() }} that is recorded</p>
                                    <p class="text-ink-soft">
                                        An imported {{ $run->type->noun() }} is recorded as any other is, so this import tells {{ $several ? 'them' : 'it' }}
                                        of up to {{ number_format($listeners->records) }} {{ $run->type->noun($listeners->records) }}, one at a time.
                                        If {{ $several ? 'they' : 'it' }} should not act on records from the past,
                                        turn {{ $several ? 'them' : 'it' }} off before you import, and on again afterwards.
                                    </p>
                                </div>
                            @endif

                            @if ($run->issue_count > 0)
                                <p class="text-ink-soft">
                                    {{ number_format($run->issue_count) }} {{ $run->issue_count === 1 ? 'row needs' : 'rows need' }} attention.
                                    @if ($run->isFromSource())
                                        Import the rows that passed, and download the rest to fix.
                                    @else
                                        Fix the file and upload it again, or import the rows that passed and download the rest to fix.
                                        A corrected file with the same columns keeps this matching.
                                    @endif
                                </p>
                            @endif
                        @endif

                        <div class="flex flex-wrap items-center gap-3">
                            @if ($this->importAction->isVisible())
                                {{ $this->importAction }}
                            @endif
                            @if ($this->downloadErrorsAction->isVisible())
                                {{ $this->downloadErrorsAction }}
                            @endif
                            {{ $this->changeMatchingAction }}
                            {{ $this->discardAction }}
                        </div>
                    </section>
                @else
                    <div class="flex flex-wrap items-center gap-3">
                        @if ($this->continueAction->isVisible())
                            {{ $this->continueAction }}
                        @endif
                        @if ($this->downloadErrorsAction->isVisible())
                            {{ $this->downloadErrorsAction }}
                        @endif
                        <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\Imports::getUrl()">Back to imports</x-filament::button>
                    </div>
                @endif
        @endswitch

        @if ($hasRows && $run->status !== ImportRunStatus::Importing)
            <section class="flex flex-col gap-3" aria-labelledby="import-rows-heading">
                <h2 id="import-rows-heading" class="dos-eyebrow">Rows</h2>
                @if ($rowsClearedAt !== null)
                    <p class="text-ink-muted max-w-2xl text-sm">
                        What this import read was cleared on {{ $rowsClearedAt->format('F j, Y') }}: DonorOS keeps it for {{ $rowsKeptDays }} days after an import finishes. Each row keeps its outcome and its link to the record it became.
                    </p>
                @elseif ($rowsKeptUntil !== null)
                    <p class="text-ink-muted max-w-2xl text-sm">
                        DonorOS keeps what this import read until {{ $rowsKeptUntil->format('F j, Y') }}. After that each row keeps its outcome and its link to the record it became, and the rows that were not imported can no longer be downloaded.
                    </p>
                @endif
                {{ $this->table }}
            </section>
        @endif
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
