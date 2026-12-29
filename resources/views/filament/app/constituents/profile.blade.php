@php
    use App\Enums\Ability;
    use App\Enums\ProfileScope;
    use App\Filament\Resources\Constituents\ConstituentResource;
    use Illuminate\Support\Facades\Gate;

    $constituent = $profile->constituent;
    $isHouseholdView = $profile->scope === ProfileScope::Household;
@endphp

<x-filament-panels::page>
    {{-- Status, consent, tags, and the individual or household switch --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-1.5">
            <x-filament::badge color="gray">{{ $isHouseholdView ? 'Household' : $constituent->type->getLabel() }}</x-filament::badge>

            @if ($constituent->isArchived())
                <x-filament::badge color="gray">Archived</x-filament::badge>
            @endif

            @if (! $isHouseholdView)
                @if ($constituent->is_deceased)
                    <x-filament::badge color="gray">Deceased</x-filament::badge>
                @endif

                @if ($constituent->anonymous_donor)
                    <x-filament::badge color="info">Anonymous</x-filament::badge>
                @endif

                @if ($constituent->do_not_email)
                    <x-filament::badge color="warning">Do Not Email</x-filament::badge>
                @endif

                @if ($constituent->do_not_mail)
                    <x-filament::badge color="warning">Do Not Mail</x-filament::badge>
                @endif

                @if ($constituent->do_not_call)
                    <x-filament::badge color="warning">Do Not Call</x-filament::badge>
                @endif
            @endif

            @foreach ($profile->tags as $tag)
                <span class="dos-pill">{{ $tag->name }}</span>
            @endforeach
        </div>

        @if ($profile->hasHouseholdView)
            <div class="bg-rail ring-hairline inline-flex rounded-lg p-0.5 ring-1" role="group" aria-label="View as">
                @foreach (ProfileScope::cases() as $option)
                    <button
                        type="button"
                        wire:click="$set('scope', '{{ $option->value }}')"
                        aria-pressed="{{ $profile->scope === $option ? 'true' : 'false' }}"
                        @class([
                            'rounded-md px-3 py-1 text-sm font-medium transition',
                            'bg-panel text-ink ring-hairline ring-1 dark:bg-gray-800' => $profile->scope === $option,
                            'text-ink-muted hover:text-ink' => $profile->scope !== $option,
                        ])
                    >
                        {{ $option->getLabel() }}
                    </button>
                @endforeach
            </div>
        @endif
    </div>

    <div class="grid items-start gap-6 page-lg:grid-cols-[20rem_minmax(0,1fr)]">
        {{-- Giving rail --}}
        <aside class="flex flex-col gap-4 page-lg:sticky page-lg:top-20" aria-label="Giving summary">
            <section class="dos-card flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <h2 class="dos-eyebrow">{{ $isHouseholdView ? 'Household lifetime giving' : 'Lifetime giving' }}</h2>
                    <p class="dos-figure text-3xl">{{ $money->format($profile->lifetime->hardCreditCents, $profile->currency) }}</p>
                    <p class="text-ink-muted text-sm tabular-nums">
                        @if ($profile->lifetime->giftCount > 0)
                            {{ $profile->lifetime->giftCount }} {{ Str::plural('gift', $profile->lifetime->giftCount) }}
                            · last {{ $profile->lifetime->lastGiftOn?->format('M j, Y') }}
                        @else
                            No gifts yet
                        @endif
                    </p>
                </div>

                <dl class="border-hairline grid grid-cols-2 gap-x-4 gap-y-3 border-t pt-4 text-sm">
                    <div class="flex flex-col gap-0.5">
                        <dt class="text-ink-muted">{{ $profile->yearLabel }} to date</dt>
                        <dd class="text-ink font-medium tabular-nums">{{ $money->format($profile->yearToDate->hardCreditCents, $profile->currency) }}</dd>
                    </div>
                    <div class="flex flex-col gap-0.5">
                        <dt class="text-ink-muted">Tax-deductible</dt>
                        <dd class="text-ink font-medium tabular-nums">{{ $money->format($profile->lifetime->taxDeductibleCents, $profile->currency) }}</dd>
                    </div>
                </dl>

                @foreach ($profile->otherCurrencies as $other)
                    <p class="text-ink-muted text-sm tabular-nums">
                        Also {{ $money->format($other->hardCreditCents, $other->currency) }} in {{ $other->currency }}
                    </p>
                @endforeach

                {{-- Recognition is kept apart from the receipted figures above. --}}
                <div class="bg-rail ring-hairline flex flex-col gap-0.5 rounded-lg p-3 ring-1">
                    <div class="flex items-baseline justify-between gap-3">
                        <h3 class="text-ink-soft text-sm font-medium">Soft-credited influence</h3>
                        <p class="text-ink text-sm font-semibold tabular-nums">{{ $money->format($profile->lifetime->softCreditCents, $profile->currency) }}</p>
                    </div>
                    <p class="text-ink-muted text-xs">Recognition for gifts others made. Not revenue and not tax-deductible.</p>
                </div>
            </section>

            @if ($profile->recurringPlans->isNotEmpty() || $profile->pledges->isNotEmpty())
                <section class="dos-card flex flex-col gap-4 p-5">
                    @if ($profile->recurringPlans->isNotEmpty())
                        <div class="flex flex-col gap-2">
                            <h2 class="dos-eyebrow">Recurring giving</h2>

                            @foreach ($profile->recurringPlans as $plan)
                                <div class="flex items-center justify-between gap-3 text-sm">
                                    <div class="flex min-w-0 flex-col">
                                        <span class="text-ink font-medium tabular-nums">
                                            {{ $money->format($plan->amount_cents, $plan->currency) }}
                                            <span class="text-ink-muted font-normal">{{ Str::lower($plan->frequency->getLabel()) }}</span>
                                        </span>
                                        <span class="text-ink-muted truncate text-xs">
                                            {{ $isHouseholdView ? $plan->constituent->display_name.' · ' : '' }}{{ $plan->fund?->name ?? 'Undesignated' }}
                                        </span>
                                    </div>
                                    <x-filament::badge :color="$plan->status->getColor()">{{ $plan->status->getLabel() }}</x-filament::badge>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if ($profile->pledges->isNotEmpty())
                        <div @class(['flex flex-col gap-3', 'border-hairline border-t pt-4' => $profile->recurringPlans->isNotEmpty()])>
                            <h2 class="dos-eyebrow">Open pledges</h2>

                            @foreach ($profile->pledges as $progress)
                                <div class="flex flex-col gap-1.5 text-sm">
                                    <div class="flex items-baseline justify-between gap-3">
                                        <span class="text-ink font-medium tabular-nums">{{ $money->format($progress->balance->pledgedCents, $progress->balance->currency) }} pledged</span>
                                        <span class="text-ink-muted text-xs tabular-nums">{{ $progress->percent }}%</span>
                                    </div>
                                    <x-meter :percent="$progress->percent" label="Pledge paid" />
                                    <div class="text-ink-muted flex items-baseline justify-between gap-3 text-xs tabular-nums">
                                        <span>{{ $money->format($progress->balance->receivedCents, $progress->balance->currency) }} paid</span>
                                        <span>{{ $money->format($progress->balance->outstandingCents, $progress->balance->currency) }} remaining</span>
                                    </div>
                                    <span class="text-ink-muted truncate text-xs">
                                        {{ $progress->pledge->campaign?->name ?? $progress->pledge->fund?->name ?? 'Undesignated' }}
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif

            @if ($profile->members->isNotEmpty())
                <section class="dos-card flex flex-col gap-3 p-5">
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 class="dos-eyebrow">Household</h2>
                        <span class="text-ink-muted truncate text-xs">{{ $profile->household?->name }}</span>
                    </div>

                    <ul class="flex flex-col gap-2 text-sm">
                        @foreach ($profile->members as $member)
                            <li class="flex items-center justify-between gap-3">
                                <div class="flex min-w-0 flex-col">
                                    @if ($member->is($constituent))
                                        <span class="text-ink truncate font-medium">{{ $member->display_name }}</span>
                                    @else
                                        <a class="dos-link truncate" href="{{ ConstituentResource::getUrl('view', ['record' => $member]) }}">{{ $member->display_name }}</a>
                                    @endif
                                    <span class="text-ink-muted text-xs">{{ $member->household_role?->getLabel() }}</span>
                                </div>

                                @can(Ability::ManageConstituents)
                                    @if ($profile->hasHouseholdView)
                                        <div class="flex shrink-0 items-center gap-2">
                                            {{ ($this->changeHouseholdRoleAction)(['member' => $member->id]) }}
                                            {{ ($this->removeHouseholdMemberAction)(['member' => $member->id]) }}
                                        </div>
                                    @endif
                                @endcan
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            {{-- An organization's people, or the organizations a person belongs to --}}
            @if ($profile->affiliationCount > 0 || Gate::allows(Ability::ManageConstituents))
                <section class="dos-card flex flex-col gap-3 p-5" aria-labelledby="affiliations-heading" data-affiliations>
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 id="affiliations-heading" class="dos-eyebrow">{{ $constituent->isOrganization() ? 'People' : 'Organizations' }}</h2>
                        @can(Ability::ManageConstituents)
                            {{ $this->addAffiliationAction }}
                        @endcan
                    </div>

                    @if ($profile->affiliationCount === 0)
                        <p class="text-ink-muted text-sm">{{ $constituent->isOrganization() ? 'No people added' : 'No organizations added' }}</p>
                    @else
                        <ul class="flex flex-col gap-2 text-sm">
                            @foreach ($profile->affiliations as $affiliation)
                                @php($other = $constituent->isOrganization() ? $affiliation->constituent : $affiliation->organization)
                                <li wire:key="affiliation-{{ $affiliation->id }}" class="flex items-center justify-between gap-3">
                                    <div class="flex min-w-0 flex-col">
                                        <a class="dos-link truncate" href="{{ ConstituentResource::getUrl('view', ['record' => $other]) }}">{{ $other->display_name }}</a>
                                        <span class="text-ink-muted text-xs">
                                            {{ $affiliation->inWords() }}{{ $affiliation->is_primary_contact ? ' · Primary contact' : '' }}{{ $affiliation->ended_on === null ? '' : ' · Ended '.$affiliation->ended_on->format('M j, Y') }}
                                        </span>
                                    </div>

                                    @can(Ability::ManageConstituents)
                                        <div class="flex shrink-0 items-center gap-2">
                                            {{ ($this->editAffiliationAction)(['affiliation' => $affiliation->id]) }}
                                            {{ ($this->removeAffiliationAction)(['affiliation' => $affiliation->id]) }}
                                        </div>
                                    @endcan
                                </li>
                            @endforeach
                        </ul>

                        @if ($profile->affiliationCount > $profile->affiliations->count())
                            <button type="button" class="dos-link self-start text-sm" wire:click="showMoreAffiliations">
                                Show more of {{ number_format($profile->affiliationCount) }}
                            </button>
                        @endif
                    @endif
                </section>
            @endif

            {{-- The people a person is connected to outside their household --}}
            @if ($constituent->isIndividual() && ($profile->connectionCount > 0 || Gate::allows(Ability::ManageConstituents)))
                <section class="dos-card flex flex-col gap-3 p-5" aria-labelledby="connections-heading" data-connections>
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 id="connections-heading" class="dos-eyebrow">Connections</h2>
                        @can(Ability::ManageConstituents)
                            {{ $this->addConnectionAction }}
                        @endcan
                    </div>

                    @if ($profile->connectionCount === 0)
                        <p class="text-ink-muted text-sm">No family, friends, or introductions added</p>
                    @else
                        <ul class="flex flex-col gap-2 text-sm">
                            @foreach ($profile->connections as $connection)
                                @php($other = $connection->other($constituent))
                                <li wire:key="connection-{{ $connection->id }}" class="flex items-center justify-between gap-3">
                                    <div class="flex min-w-0 flex-col">
                                        <a class="dos-link truncate" href="{{ ConstituentResource::getUrl('view', ['record' => $other]) }}">{{ $other->display_name }}</a>
                                        <span class="text-ink-muted text-xs">
                                            {{ $connection->roleFor($constituent)->getLabel() }}{{ $connection->description === null ? '' : ' · '.$connection->description }}
                                        </span>
                                    </div>

                                    @can(Ability::ManageConstituents)
                                        <div class="flex shrink-0 items-center gap-2">
                                            {{ ($this->editConnectionAction)(['connection' => $connection->id]) }}
                                            {{ ($this->removeConnectionAction)(['connection' => $connection->id]) }}
                                        </div>
                                    @endcan
                                </li>
                            @endforeach
                        </ul>

                        @if ($profile->connectionCount > $profile->connections->count())
                            <button type="button" class="dos-link self-start text-sm" wire:click="showMoreConnections">
                                Show more of {{ number_format($profile->connectionCount) }}
                            </button>
                        @endif
                    @endif
                </section>
            @endif

            <section class="dos-card flex flex-col gap-3 p-5">
                <h2 class="dos-eyebrow">Contact</h2>

                <dl class="flex flex-col gap-2 text-sm">
                    <div class="flex items-start gap-2">
                        <dt><x-filament::icon icon="heroicon-o-envelope" class="text-ink-muted mt-0.5 size-4" /><span class="sr-only">Email</span></dt>
                        <dd class="text-ink-soft min-w-0 break-words">{{ $constituent->primaryEmail?->email ?? 'No email on file' }}</dd>
                    </div>
                    <div class="flex items-start gap-2">
                        <dt><x-filament::icon icon="heroicon-o-phone" class="text-ink-muted mt-0.5 size-4" /><span class="sr-only">Phone</span></dt>
                        <dd class="text-ink-soft tabular-nums">{{ $constituent->primaryPhone?->number ?? 'No phone on file' }}</dd>
                    </div>
                </dl>
            </section>

            <section class="dos-card flex flex-col gap-3 p-5" aria-labelledby="addresses-heading">
                <div class="flex items-baseline justify-between gap-3">
                    <h2 id="addresses-heading" class="dos-eyebrow">Addresses</h2>
                    @can(Ability::ManageConstituents)
                        {{ $this->addAddressAction }}
                    @endcan
                </div>

                @if ($profile->addresses->isEmpty())
                    <p class="text-ink-muted text-sm">No address on file</p>
                @else
                    <ul class="divide-hairline flex flex-col divide-y text-sm">
                        @foreach ($profile->addresses as $address)
                            <li class="flex flex-col gap-1.5 py-3 first:pt-0 last:pb-0">
                                <address class="text-ink-soft not-italic">
                                    @foreach ($address->lines() as $line)
                                        <span class="block">{{ $line }}</span>
                                    @endforeach
                                </address>

                                <p class="text-ink-muted flex flex-wrap items-center gap-x-1.5 text-xs">
                                    <span>{{ $address->type->getLabel() }}</span>
                                    @if ($address->is_primary)
                                        <span class="dos-pill">Primary</span>
                                    @endif
                                    @if ($profile->hasHouseholdView)
                                        <span>· {{ $address->household_id === null ? 'This person only' : 'Household' }}</span>
                                    @endif
                                </p>

                                @can(Ability::ManageConstituents)
                                    <div class="flex items-center gap-3">
                                        @unless ($address->is_primary)
                                            {{ ($this->makeAddressPrimaryAction)(['address' => $address->id]) }}
                                        @endunless
                                        {{ ($this->editAddressAction)(['address' => $address->id]) }}
                                        {{ ($this->removeAddressAction)(['address' => $address->id]) }}
                                    </div>
                                @endcan
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="dos-card flex flex-col gap-3 p-5" aria-labelledby="receipts-heading">
                <h2 id="receipts-heading" class="dos-eyebrow">Receipts and statements</h2>

                @include('filament.app.receipts.history', ['receipts' => $receipts])
            </section>

            {{-- What enabled extensions add --}}
            @foreach ($extensionSections as $key => $section)
                <section class="dos-card flex flex-col gap-3 p-5" aria-labelledby="extension-{{ $key }}-heading" data-extension-section="{{ $key }}">
                    <h2 id="extension-{{ $key }}-heading" class="dos-eyebrow">{{ $section['heading'] }}</h2>

                    {{ $section['body'] }}
                </section>
            @endforeach
        </aside>

        {{-- Timeline --}}
        <section class="flex min-w-0 flex-col gap-4" aria-label="Timeline">
            @can(Ability::ManageConstituents)
                <form wire:submit="logInteraction" class="dos-card flex flex-col gap-3 p-4">
                    {{ $this->composer }}

                    <div class="flex items-center justify-between gap-3">
                        <p class="text-ink-muted text-xs">
                            {{ $isHouseholdView ? 'Saved to the household.' : 'Saved to '.$constituent->display_name.'.' }}
                        </p>
                        <x-filament::button type="submit" size="sm">Add to timeline</x-filament::button>
                    </div>
                </form>
            @endcan

            <div class="dos-tabs" role="tablist" aria-label="Show">
                @foreach ($filters as $option)
                    <button
                        type="button"
                        role="tab"
                        wire:click="$set('filter', '{{ $option->value }}')"
                        aria-selected="{{ $filter === $option->value ? 'true' : 'false' }}"
                        class="dos-tab"
                    >
                        {{ $option->getLabel() }}
                    </button>
                @endforeach
            </div>

            @if ($timeline->entries->isEmpty())
                <div class="dos-card text-ink-muted p-8 text-center text-sm">Nothing here yet.</div>
            @else
                <ol class="dos-card divide-hairline flex flex-col divide-y">
                    @foreach ($timeline->entries as $entry)
                        <li wire:key="{{ $entry->key }}" class="flex gap-3 p-4">
                            @include('filament.app.partials.timeline-entry', ['entry' => $entry, 'showMember' => $isHouseholdView])
                        </li>
                    @endforeach
                </ol>

                @if ($timeline->hasMore)
                    <div class="flex justify-center">
                        <x-filament::button color="gray" size="sm" wire:click="showMore">Show earlier activity</x-filament::button>
                    </div>
                @endif
            @endif
        </section>
    </div>
</x-filament-panels::page>
