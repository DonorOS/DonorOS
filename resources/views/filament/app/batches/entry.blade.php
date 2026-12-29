@php
    use App\Filament\Resources\Constituents\ConstituentResource;
    use App\Filament\Resources\Gifts\GiftResource;

    $currency = $summary->currency;
    $isOpen = $batch->isOpen();
    $entryErrors = collect($errors->get('entry.*'))->flatten();
@endphp

<x-filament-panels::page>
    <div
        x-data="batchEntry(@js(['storageKey' => "donoros.batch.{$batch->id}.entry", 'canEnter' => $isOpen, 'debug' => (bool) config('app.debug')]))"
        x-on:batch-row-saved.window="rowSaved()"
        x-on:batch-focus.window="focus($event.detail.field)"
        class="flex flex-col gap-4"
    >
        {{-- What the batch is, and whether everything in it is saved --}}
        <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
            <div class="flex flex-wrap items-center gap-1.5">
                <x-filament::badge :color="$batch->status->getColor()">{{ $batch->status->getLabel() }}</x-filament::badge>
                <span class="dos-pill">Deposit {{ $batch->deposit_date?->format('M j, Y') ?? 'date not set' }}</span>
                <span class="dos-pill">{{ $batch->default_payment_method->getLabel() }}</span>
                @if ($batch->defaultFund !== null)
                    <span class="dos-pill">{{ $batch->defaultFund->name }}</span>
                @endif
                @if ($batch->defaultCampaign !== null)
                    <span class="dos-pill">{{ $batch->defaultCampaign->name }}</span>
                @endif
                @if ($batch->created_via !== null)
                    <span class="dos-pill" title="Opened through an AI connection">via {{ $batch->created_via }}</span>
                @endif
            </div>

            <p class="text-ink-soft flex items-center gap-1.5 text-sm" role="status" aria-live="polite" data-save-status>
                <span x-cloak x-show="status === 'saving'">Saving…</span>
                <span x-cloak x-show="status === 'offline' || status === 'error' || status === 'expired'" class="text-warning-700 dark:text-warning-400 font-medium">Not saved yet</span>
                <span x-show="status === 'idle'" class="flex items-center gap-1.5">
                    @if ($batch->isPosted())
                        <x-filament::icon icon="heroicon-m-lock-closed" class="text-ink-muted size-4" />
                        <span>Posted {{ $batch->posted_at?->format('M j, Y') }}{{ $batch->postedBy === null ? '' : " by {$batch->postedBy->name}" }}</span>
                    @elseif ($summary->count === 0)
                        <span>Each gift is saved as you add it</span>
                    @else
                        <x-filament::icon icon="heroicon-m-check-circle" class="text-success-600 dark:text-success-400 size-4" />
                        <span>
                            {{ $summary->count === 1 ? '1 gift saved' : "All {$summary->count} gifts saved" }}
                            @if ($summary->lastSavedAt !== null)
                                · <time wire:key="saved-{{ $summary->lastSavedAt->getTimestamp() }}" datetime="{{ $summary->lastSavedAt->toIso8601String() }}" x-text="ago($el.dateTime, now)">just now</time>
                            @endif
                        </span>
                        <span x-cloak x-show="dirty" class="text-ink-muted">· the row you are typing is kept on this device</span>
                    @endif
                </span>
            </p>
        </div>

        {{-- A dropped connection or an ended session: say so, and lose nothing --}}
        <div x-cloak x-show="status === 'offline' || status === 'error'" role="alert" class="dos-card ring-warning-600/30 dark:ring-warning-400/30 flex flex-wrap items-center justify-between gap-3 px-4 py-3">
            <div class="text-sm">
                <p class="text-ink font-medium">That was not saved yet</p>
                <p class="text-ink-soft" x-text="status === 'offline'
                    ? 'The connection dropped. What you typed is still here, and it is kept on this device until it is saved.'
                    : 'The server could not save it. What you typed is still here, and it is kept on this device until it is saved.'"></p>
            </div>
            <x-filament::button color="gray" x-on:click="retry()">Try again</x-filament::button>
        </div>

        <div x-cloak x-show="status === 'expired'" role="alert" class="dos-card ring-warning-600/30 dark:ring-warning-400/30 flex flex-wrap items-center justify-between gap-3 px-4 py-3">
            <div class="text-sm">
                <p class="text-ink font-medium">Your session ended</p>
                <p class="text-ink-soft">Every gift already in the batch is saved. Sign in again and the row you were typing will be waiting.</p>
            </div>
            <x-filament::button color="gray" x-on:click="window.location.reload()">Sign in again</x-filament::button>
        </div>

        <div x-cloak x-show="restored" class="dos-card flex flex-wrap items-center justify-between gap-3 px-4 py-2.5 text-sm">
            <p class="text-ink-soft">The row you were typing was restored.</p>
            <button type="button" class="dos-link text-sm" x-on:click="restored = false">Dismiss</button>
        </div>

        <div class="relative z-10 flex flex-col gap-3 lg:sticky lg:top-16">
            {{-- Reconciliation against the control totals --}}
            <div class="dos-card grid grid-cols-2 gap-x-8 gap-y-3 px-4 py-3 tabular-nums page-lg:grid-cols-4" data-reconciliation>
                <div>
                    <p class="dos-eyebrow">Gifts entered</p>
                    <p class="dos-figure text-lg">
                        {{ number_format($summary->count) }}
                        @if ($summary->expectedCount !== null)
                            <span class="text-ink-muted text-sm font-normal">of {{ number_format($summary->expectedCount) }}</span>
                        @endif
                    </p>
                </div>
                <div>
                    <p class="dos-eyebrow">Running total</p>
                    <p class="dos-figure text-lg">{{ $money->format($summary->totalCents, $currency) }}</p>
                </div>
                <div>
                    <p class="dos-eyebrow">Control total</p>
                    <p class="dos-figure text-lg">
                        @if ($summary->expectedTotalCents !== null)
                            {{ $money->format($summary->expectedTotalCents, $currency) }}
                        @else
                            <span class="text-ink-muted font-normal">—</span>
                        @endif
                    </p>
                </div>
                <div>
                    <p class="dos-eyebrow">Difference</p>
                    @if (! $summary->hasControlTotals)
                        <p class="text-ink-muted text-sm">No control totals set</p>
                    @elseif ($summary->isBalanced)
                        <p class="flex items-center gap-2">
                            <span class="text-success-700 dark:text-success-400 text-lg font-semibold tracking-tight">{{ $money->format(0, $currency) }}</span>
                            <span class="dos-pill text-success-700 ring-success-600/30 dark:text-success-400 dark:ring-success-400/30">Balanced</span>
                        </p>
                    @else
                        <p class="text-warning-700 dark:text-warning-400 flex flex-wrap items-baseline gap-x-2 text-lg font-semibold tracking-tight">
                            @if (($summary->totalDifferenceCents ?? 0) !== 0)
                                <span>{{ $money->format(abs($summary->totalDifferenceCents), $currency) }} {{ $summary->totalDifferenceCents < 0 ? 'to go' : 'over' }}</span>
                            @endif
                            @if (($summary->countDifference ?? 0) !== 0)
                                <span class="text-sm font-medium">{{ number_format(abs($summary->countDifference)) }} {{ abs($summary->countDifference) === 1 ? 'gift' : 'gifts' }} {{ $summary->countDifference < 0 ? 'to go' : 'over' }}</span>
                            @endif
                        </p>
                    @endif
                </div>
            </div>

            {{-- The row being keyed --}}
            @if ($isOpen)
                <form wire:submit="addGift" x-ref="form" class="dos-card @container px-4 py-3" autocomplete="off" novalidate>
                    {{-- One line where the card has room for it, and otherwise two of four. --}}
                    <div class="grid grid-cols-2 items-end gap-3 @xl:grid-cols-4 @min-[62rem]:grid-cols-[minmax(12rem,1.4fr)_7.5rem_6.5rem_9.25rem_minmax(8.5rem,1fr)_minmax(8.5rem,1fr)_auto]">
                        <div class="relative col-span-2 @min-[62rem]:col-span-1">
                            <label for="batch-donor" class="dos-eyebrow mb-1 block">Donor</label>

                            @if ($donor !== null)
                                <div class="bg-panel ring-field flex h-9 items-center justify-between gap-2 rounded-lg px-3 ring-1 dark:bg-white/5">
                                    <span class="text-ink truncate text-sm font-medium">{{ $donor->display_name }}</span>
                                    <button type="button" wire:click="clearDonor" tabindex="-1" class="dos-link shrink-0 text-xs">Change</button>
                                </div>
                            @else
                                <x-filament::input.wrapper :valid="! $errors->has('entry.donor_id')">
                                    <x-filament::input
                                        id="batch-donor"
                                        type="text"
                                        x-ref="donor"
                                        wire:model.live.debounce.200ms="donorSearch"
                                        placeholder="Name, household, or email"
                                        role="combobox"
                                        aria-autocomplete="list"
                                        aria-controls="batch-donor-matches"
                                        aria-expanded="{{ $donorSearch === '' ? 'false' : 'true' }}"
                                        autofocus
                                        x-on:input="active = 0"
                                        x-on:keydown.arrow-down.prevent="move(1)"
                                        x-on:keydown.arrow-up.prevent="move(-1)"
                                        x-on:keydown.enter.prevent="choose()"
                                        x-on:keydown.escape="$wire.donorSearch = ''; $wire.$refresh()"
                                    />
                                </x-filament::input.wrapper>

                                @if (trim($donorSearch) !== '' && $newDonor === null)
                                    <ul
                                        id="batch-donor-matches"
                                        x-ref="matches"
                                        data-for="{{ $donorSearch }}"
                                        role="listbox"
                                        class="dos-card absolute top-full left-0 z-20 mt-1 max-h-80 w-full min-w-72 overflow-y-auto py-1 shadow-lg"
                                    >
                                        @foreach ($matches as $match)
                                            <li
                                                wire:key="match-{{ $match->id }}"
                                                data-match
                                                role="option"
                                                wire:click="chooseDonor({{ $match->id }})"
                                                x-on:mouseenter="active = {{ $loop->index }}"
                                                x-bind:aria-selected="active === {{ $loop->index }}"
                                                x-bind:class="active === {{ $loop->index }} ? 'bg-gray-950/5 dark:bg-white/10' : ''"
                                                class="cursor-pointer px-3 py-1.5 text-sm"
                                            >
                                                <span class="text-ink font-medium">{{ $match->name }}</span>
                                                @if ($match->detail !== null)
                                                    <span class="text-ink-muted block truncate text-xs">{{ $match->detail }}</span>
                                                @endif
                                            </li>
                                        @endforeach
                                        <li
                                            wire:key="match-new"
                                            data-match
                                            role="option"
                                            wire:click="startNewDonor"
                                            x-on:mouseenter="active = {{ $matches->count() }}"
                                            x-bind:aria-selected="active === {{ $matches->count() }}"
                                            x-bind:class="active === {{ $matches->count() }} ? 'bg-gray-950/5 dark:bg-white/10' : ''"
                                            class="border-hairline text-primary-600 dark:text-primary-400 cursor-pointer px-3 py-1.5 text-sm font-medium {{ $matches->isEmpty() ? '' : 'mt-1 border-t' }}"
                                        >
                                            + New constituent “{{ trim($donorSearch) }}”
                                        </li>
                                    </ul>
                                @endif

                                @if ($newDonor !== null)
                                    <div
                                        class="dos-card absolute top-full left-0 z-20 mt-1 w-[26rem] max-w-[calc(100vw-3rem)] p-4 shadow-lg"
                                        data-new-donor
                                        x-init="$nextTick(() => $el.querySelector('[data-first]')?.focus())"
                                        x-on:keydown.enter.prevent.stop="$wire.createDonor()"
                                        x-on:keydown.escape.prevent.stop="$wire.cancelNewDonor()"
                                    >
                                        <p class="text-ink text-sm font-semibold">New constituent</p>
                                        <div class="mt-2 flex gap-4 text-sm">
                                            <label class="flex items-center gap-1.5">
                                                <input type="radio" value="individual" wire:model.live="newDonor.type" class="text-primary-600" /> Individual
                                            </label>
                                            <label class="flex items-center gap-1.5">
                                                <input type="radio" value="organization" wire:model.live="newDonor.type" class="text-primary-600" /> Organization
                                            </label>
                                        </div>
                                        <div class="mt-3 grid grid-cols-2 gap-3">
                                            @if (($newDonor['type'] ?? null) === 'organization')
                                                <div class="col-span-2">
                                                    <label for="new-donor-organization" class="dos-eyebrow mb-1 block">Organization name</label>
                                                    <x-filament::input.wrapper :valid="! $errors->has('newDonor.organization_name')">
                                                        <x-filament::input id="new-donor-organization" type="text" wire:model="newDonor.organization_name" data-first />
                                                    </x-filament::input.wrapper>
                                                </div>
                                            @else
                                                <div>
                                                    <label for="new-donor-first" class="dos-eyebrow mb-1 block">First name</label>
                                                    <x-filament::input.wrapper :valid="! $errors->has('newDonor.first_name')">
                                                        <x-filament::input id="new-donor-first" type="text" wire:model="newDonor.first_name" data-first />
                                                    </x-filament::input.wrapper>
                                                </div>
                                                <div>
                                                    <label for="new-donor-last" class="dos-eyebrow mb-1 block">Last name</label>
                                                    <x-filament::input.wrapper :valid="! $errors->has('newDonor.last_name')">
                                                        <x-filament::input id="new-donor-last" type="text" wire:model="newDonor.last_name" />
                                                    </x-filament::input.wrapper>
                                                </div>
                                            @endif
                                            <div class="col-span-2">
                                                <label for="new-donor-email" class="dos-eyebrow mb-1 block">Email <span class="font-normal normal-case">(optional)</span></label>
                                                <x-filament::input.wrapper :valid="! $errors->has('newDonor.email')">
                                                    <x-filament::input id="new-donor-email" type="email" wire:model="newDonor.email" />
                                                </x-filament::input.wrapper>
                                            </div>
                                        </div>
                                        @foreach (collect($errors->get('newDonor.*'))->flatten() as $message)
                                            <p class="text-danger-600 dark:text-danger-400 mt-2 text-xs">{{ $message }}</p>
                                        @endforeach
                                        <div class="mt-3 flex items-center justify-between gap-3">
                                            <p class="text-ink-muted text-xs">Enter creates · Esc cancels</p>
                                            <div class="flex gap-2">
                                                <x-filament::button color="gray" size="sm" wire:click="cancelNewDonor" tabindex="-1">Cancel</x-filament::button>
                                                <x-filament::button size="sm" wire:click="createDonor">Create and choose</x-filament::button>
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            @endif
                        </div>

                        <div>
                            <label for="batch-amount" class="dos-eyebrow mb-1 block">Amount</label>
                            <x-filament::input.wrapper prefix="$" :valid="! $errors->has('entry.amount')">
                                <x-filament::input id="batch-amount" type="text" inputmode="decimal" x-ref="amount" wire:model="entry.amount" placeholder="0.00" />
                            </x-filament::input.wrapper>
                        </div>

                        <div>
                            <label for="batch-check" class="dos-eyebrow mb-1 block">{{ $takesCheckNumber ? 'Check no.' : 'Reference' }}</label>
                            <x-filament::input.wrapper :valid="! $errors->has('entry.check_number')" :disabled="! $takesCheckNumber">
                                <x-filament::input
                                    id="batch-check"
                                    type="text"
                                    class="font-mono"
                                    maxlength="32"
                                    wire:model="entry.check_number"
                                    x-on:change="$wire.$refresh()"
                                    :disabled="! $takesCheckNumber"
                                />
                            </x-filament::input.wrapper>
                        </div>

                        <div>
                            <label for="batch-date" class="dos-eyebrow mb-1 block">Gift date</label>
                            <x-filament::input.wrapper :valid="! $errors->has('entry.gift_date')">
                                <x-filament::input id="batch-date" type="date" wire:model="entry.gift_date" />
                            </x-filament::input.wrapper>
                        </div>

                        <div>
                            <label for="batch-fund" class="dos-eyebrow mb-1 block">Fund</label>
                            <x-filament::input.wrapper :valid="! $errors->has('entry.fund_id')">
                                <x-filament::input.select id="batch-fund" wire:model="entry.fund_id" x-on:keydown.enter.prevent="$refs.form.requestSubmit()">
                                    <option value="">Choose a fund</option>
                                    @foreach ($funds as $id => $name)
                                        <option value="{{ $id }}">{{ $name }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div>
                            <label for="batch-campaign" class="dos-eyebrow mb-1 block">Campaign</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="batch-campaign" wire:model="entry.campaign_id" x-on:keydown.enter.prevent="$refs.form.requestSubmit()">
                                    <option value="">None</option>
                                    @foreach ($campaigns as $id => $name)
                                        <option value="{{ $id }}">{{ $name }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="col-span-2 @xl:col-span-1">
                            <x-filament::button type="submit" class="w-full">Add</x-filament::button>
                        </div>
                    </div>

                    <div class="mt-2 flex flex-wrap items-center justify-between gap-x-6 gap-y-1">
                        <div class="text-sm">
                            @foreach ($entryErrors as $message)
                                <p class="text-danger-600 dark:text-danger-400" data-entry-error>{{ $message }}</p>
                            @endforeach
                            @if ($duplicateMessage !== null)
                                <p class="text-warning-700 dark:text-warning-400" data-duplicate-warning>{{ $duplicateMessage }} You can still add it.</p>
                            @endif
                            @if ($entryErrors->isEmpty() && $duplicateMessage === null)
                                <p class="text-ink-muted text-xs">Enter saves the gift and starts the next one.</p>
                            @endif
                        </div>
                        <div class="flex items-center gap-4">
                            @if ($summary->count > 0)
                                <button type="button" wire:click="repeatLast" tabindex="-1" class="text-ink-soft hover:text-ink text-sm font-medium">Repeat last fund and date</button>
                            @endif
                            {{ $this->detailsAction }}
                        </div>
                    </div>
                </form>
            @elseif ($batch->isPosted())
                <div class="dos-card flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
                    <p class="text-ink-soft">This batch is posted. Its gifts are part of the ledger and are corrected there, by reversal or adjustment. Print the deposit summary to send with the deposit, then issue the receipts.</p>
                </div>
            @else
                <div class="dos-card px-4 py-3 text-sm">
                    <p class="text-ink-soft">This batch is closed for review. Post it, or reopen it to make a correction.</p>
                </div>
            @endif
        </div>

        {{-- The batch so far, newest first --}}
        <div class="dos-card relative overflow-x-auto">
            <table class="w-full text-sm" data-batch-ledger>
                <thead>
                    <tr class="border-hairline border-b text-left">
                        <th class="dos-eyebrow w-12 px-4 py-2.5 font-medium">#</th>
                        <th class="dos-eyebrow px-3 py-2.5 font-medium">Donor</th>
                        <th class="dos-eyebrow px-3 py-2.5 font-medium">{{ $takesCheckNumber ? 'Check no.' : 'Reference' }}</th>
                        <th class="dos-eyebrow px-3 py-2.5 font-medium">Gift date</th>
                        <th class="dos-eyebrow px-3 py-2.5 font-medium">Fund</th>
                        <th class="dos-eyebrow px-3 py-2.5 text-right font-medium">Amount</th>
                        <th class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-hairline divide-y">
                    @forelse ($rows as $gift)
                        <tr wire:key="gift-{{ $gift->id }}" @class(['dos-row-saved' => $gift->id === $savedGiftId])>
                            <td class="text-ink-muted px-4 py-2 tabular-nums">{{ $rows->count() - $loop->index }}</td>
                            <td class="px-3 py-2">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <a href="{{ ConstituentResource::getUrl('view', ['record' => $gift->donor_id]) }}" tabindex="-1" class="text-ink font-medium hover:underline">{{ $gift->donor->display_name }}</a>
                                    @if (in_array($gift->id, $summary->duplicateGiftIds, true))
                                        <span class="dos-pill text-warning-700 ring-warning-600/30 dark:text-warning-400 dark:ring-warning-400/30">Check entered twice</span>
                                    @endif
                                    @if ($gift->designations->count() > 1)
                                        <span class="dos-pill">Split</span>
                                    @endif
                                    @if ($gift->softCredits->isNotEmpty())
                                        <span class="dos-pill">Soft credit</span>
                                    @endif
                                    @if ($gift->tribute !== null)
                                        <span class="dos-pill">Tribute</span>
                                    @endif
                                    @if ($gift->tax_deductible_cents !== $gift->amount_cents)
                                        <span class="dos-pill">Benefits</span>
                                    @endif
                                </div>
                                @if (filled($gift->memo))
                                    <p class="text-ink-muted mt-0.5 max-w-md truncate text-xs">{{ $gift->memo }}</p>
                                @endif
                            </td>
                            <td class="text-ink-soft px-3 py-2"><span class="dos-code">{{ $gift->check_number ?? '—' }}</span></td>
                            <td class="text-ink-soft px-3 py-2 whitespace-nowrap tabular-nums">{{ $gift->gift_date->format('M j, Y') }}</td>
                            <td class="text-ink-soft px-3 py-2">
                                {{ $gift->designations->map(fn ($designation) => $designation->fund->name)->unique()->join(', ') }}
                                @if ($gift->designations->pluck('campaign')->filter()->isNotEmpty())
                                    <span class="text-ink-muted block text-xs">{{ $gift->designations->pluck('campaign.name')->filter()->unique()->join(', ') }}</span>
                                @endif
                            </td>
                            <td class="text-ink px-3 py-2 text-right font-medium whitespace-nowrap tabular-nums">{{ $money->format($gift->amount_cents, $gift->currency) }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">
                                @if ($isOpen)
                                    <span class="inline-flex items-center gap-3">
                                        {{ ($this->editRowAction)(['gift' => $gift->id]) }}
                                        {{ ($this->deleteRowAction)(['gift' => $gift->id]) }}
                                    </span>
                                @else
                                    <a href="{{ GiftResource::getUrl('view', ['record' => $gift]) }}" class="dos-link text-sm">View</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-10 text-center">
                                <p class="text-ink font-medium">No gifts in this batch yet</p>
                                @if ($isOpen)
                                    <p class="text-ink-muted mt-1 text-sm">Find the donor, type the amount and the check number, and press Enter.</p>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-filament-panels::page>

@script
    <script>
        Alpine.data('batchEntry', ({ storageKey, canEnter, debug }) => ({
            status: 'idle',
            dirty: false,
            restored: false,
            active: 0,
            now: Date.now(),
            lastWasAdd: false,
            clock: null,

            init() {
                this.restore()

                this.$wire.$watch('entry', () => this.keep())
                this.$wire.$watch('donorSearch', () => this.keep())

                this.$wire.$interceptRequest(({ request, onSend, onSuccess, onFailure, onError }) => {
                    const actions = Array.from(request.messages ?? [])
                        .flatMap((message) => Array.from(message.actions ?? []))
                        .map((action) => action.name)
                    const writes = actions.some((name) => ['addGift', 'createDonor', 'callMountedAction'].includes(name))

                    onSend(() => {
                        if (writes) {
                            this.status = 'saving'
                            this.lastWasAdd = actions.includes('addGift')
                        }
                    })
                    onSuccess(() => (this.status = 'idle'))
                    onFailure(() => (this.status = 'offline'))
                    onError(({ response, preventDefault }) => {
                        if ([401, 419].includes(response.status)) {
                            preventDefault()
                            this.status = 'expired'

                            return
                        }

                        if (! debug) {
                            preventDefault()
                        }

                        this.status = 'error'
                    })
                })

                this.clock = setInterval(() => (this.now = Date.now()), 20000)
            },

            destroy() {
                clearInterval(this.clock)
            },

            /**
             * Bring back the row that was being typed when the page was last
             * left, whether by a reload, a crash, or an ended session.
             */
            restore() {
                let kept = null

                try {
                    kept = JSON.parse(localStorage.getItem(storageKey) ?? 'null')
                } catch (error) {
                    kept = null
                }

                if (! canEnter) {
                    this.forget()

                    return
                }

                if (kept === null || typeof kept.entry !== 'object' || kept.entry === null) {
                    return
                }

                this.$wire.entry = { ...this.$wire.entry, ...kept.entry }
                this.$wire.donorSearch = typeof kept.search === 'string' ? kept.search : ''
                this.dirty = true
                this.restored = true
                this.$wire.$refresh()
            },

            /**
             * Keep a copy of the row on this device while it has anything in it.
             */
            keep() {
                const entry = this.$wire.entry ?? {}
                const search = this.$wire.donorSearch ?? ''

                this.dirty = Boolean(entry.donor_id) || (entry.amount ?? '') !== '' || (entry.check_number ?? '') !== '' || search !== ''

                if (! this.dirty) {
                    this.forget()

                    return
                }

                try {
                    localStorage.setItem(storageKey, JSON.stringify({ entry, search, at: Date.now() }))
                } catch (error) {
                    // Storage is full or turned off. The row is still on the page.
                }
            },

            forget() {
                try {
                    localStorage.removeItem(storageKey)
                } catch (error) {
                    // Nothing to remove.
                }
            },

            rowSaved() {
                this.forget()
                this.dirty = false
                this.restored = false
                this.active = 0
                this.now = Date.now()
                this.focus('donor')
            },

            retry() {
                if (this.lastWasAdd && this.$refs.form) {
                    this.$refs.form.requestSubmit()

                    return
                }

                this.$wire.$refresh()
            },

            focus(field) {
                this.$nextTick(() => requestAnimationFrame(() => {
                    const input = this.$refs[field]

                    if (input) {
                        input.focus()
                        input.select?.()
                    }
                }))
            },

            options() {
                return this.$refs.matches ? Array.from(this.$refs.matches.querySelectorAll('[data-match]')) : []
            },

            move(step) {
                const count = this.options().length

                if (count === 0) {
                    return
                }

                this.active = (this.active + step + count) % count
                this.options()[this.active]?.scrollIntoView({ block: 'nearest' })
            },

            /**
             * Choose the highlighted match. When Enter comes before the list
             * has caught up with what was typed, wait for it first.
             */
            async choose() {
                const typed = (this.$wire.donorSearch ?? '').trim()

                if (typed === '') {
                    return
                }

                if (! this.$refs.matches || this.$refs.matches.dataset.for !== this.$wire.donorSearch) {
                    await this.$wire.$refresh()
                    await this.$nextTick()
                    this.active = 0
                }

                const options = this.options()

                ;(options[this.active] ?? options[0])?.click()
            },

            ago(iso, now) {
                const seconds = Math.max(0, Math.round((now - new Date(iso).getTime()) / 1000))

                if (seconds < 45) {
                    return 'just now'
                }

                const minutes = Math.round(seconds / 60)

                if (minutes < 60) {
                    return minutes === 1 ? '1 minute ago' : `${minutes} minutes ago`
                }

                const hours = Math.round(minutes / 60)

                if (hours < 24) {
                    return hours === 1 ? '1 hour ago' : `${hours} hours ago`
                }

                return new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })
            },
        }))
    </script>
@endscript
