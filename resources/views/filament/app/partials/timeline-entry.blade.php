@php
    use App\Enums\Ability;
    use App\Enums\InteractionType;
    use App\Enums\TimelineEntryType;
    use App\Filament\Resources\Constituents\ConstituentResource;
    use App\Filament\Resources\Gifts\GiftResource;
@endphp

@if ($entry->type === TimelineEntryType::Gift)
    @php($gift = $entry->gift)
    <span @class([
        'flex size-8 shrink-0 items-center justify-center rounded-full',
        'bg-success-500/12 text-success-600 dark:text-success-400' => ! $gift->isReversal(),
        'bg-warning-500/12 text-warning-600 dark:text-warning-400' => $gift->isReversal(),
    ])>
        <x-filament::icon :icon="$gift->isReversal() ? 'heroicon-o-arrow-uturn-left' : 'heroicon-o-gift'" class="size-4" />
    </span>

    <div class="flex min-w-0 flex-1 flex-col gap-1">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
            <a href="{{ GiftResource::getUrl('view', ['record' => $gift]) }}" class="text-ink text-sm font-semibold tabular-nums hover:underline">
                {{ $money->format($gift->amount_cents, $gift->currency) }}
                <span class="font-normal">{{ $gift->isReversal() ? 'reversal' : 'gift' }}</span>
            </a>
            <time class="text-ink-muted text-xs tabular-nums" datetime="{{ $entry->at->toDateString() }}">{{ $entry->at->format('M j, Y') }}</time>
        </div>

        <div class="flex flex-wrap items-center gap-1.5">
            @foreach ($gift->designations as $designation)
                <span class="dos-pill">{{ $designation->fund->name }}@if ($designation->campaign) · {{ $designation->campaign->name }}@endif</span>
            @endforeach
        </div>

        <p class="text-ink-muted text-xs">
            @if ($showMember){{ $gift->donor->display_name }} · @endif{{ $gift->payment_method->getLabel() }}@if ($gift->check_number) <span class="dos-code">{{ $gift->check_number }}</span>@endif
            @if ($gift->isReversal() && $gift->reversal_reason) · {{ $gift->reversal_reason->getLabel() }}@endif
            @if ($gift->softCredits->isNotEmpty()) · Soft credit to {{ $gift->softCredits->map(fn ($credit) => $credit->constituent->display_name)->join(', ') }}@endif
            @if ($gift->tribute) · {{ $gift->tribute->type->getLabel() }} {{ $gift->tribute->honoree_name }}@endif
        </p>
    </div>
@elseif ($entry->type === TimelineEntryType::SoftCredit)
    @php($gift = $entry->gift)
    <span class="bg-info-500/12 text-info-600 dark:text-info-400 flex size-8 shrink-0 items-center justify-center rounded-full">
        <x-filament::icon icon="heroicon-o-sparkles" class="size-4" />
    </span>

    <div class="flex min-w-0 flex-1 flex-col gap-1">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
            <a href="{{ GiftResource::getUrl('view', ['record' => $gift]) }}" class="text-ink text-sm font-semibold tabular-nums hover:underline">
                {{ $money->format($entry->creditedCents, $gift->currency) }}
                <span class="font-normal">soft credit</span>
            </a>
            <time class="text-ink-muted text-xs tabular-nums" datetime="{{ $entry->at->toDateString() }}">{{ $entry->at->format('M j, Y') }}</time>
        </div>

        <p class="text-ink-muted text-xs">
            For a {{ $money->format($gift->amount_cents, $gift->currency) }} gift from
            <a class="dos-link" href="{{ ConstituentResource::getUrl('view', ['record' => $gift->donor_id]) }}">{{ $gift->donor->display_name }}</a>
            · {{ $entry->softCredits->map(fn ($credit) => ($showMember ? $credit->constituent->display_name.' as ' : '').Str::lower($credit->type->getLabel()))->join(', ') }}
            · Recognition only
        </p>
    </div>
@else
    @php($interaction = $entry->interaction)
    @php($isOpenTask = $interaction->type === InteractionType::Task && $interaction->completed_at === null)
    <span class="text-ink-muted flex size-8 shrink-0 items-center justify-center rounded-full bg-gray-950/5 dark:bg-white/8">
        <x-filament::icon :icon="$interaction->type->getIcon()" class="size-4" />
    </span>

    <div class="flex min-w-0 flex-1 flex-col gap-1">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
            <p class="text-ink text-sm font-semibold">{{ $interaction->subject ?? $interaction->type->getLabel() }}</p>
            <time class="text-ink-muted text-xs tabular-nums" datetime="{{ $entry->at->toDateString() }}">{{ $entry->at->format('M j, Y') }}</time>
        </div>

        @if ($interaction->body)
            <p class="text-ink-soft text-sm whitespace-pre-line">{{ $interaction->body }}</p>
        @endif

        <div class="text-ink-muted flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
            <span>{{ $interaction->type->getLabel() }}@if ($interaction->author) by {{ $interaction->author->name }}@endif</span>

            @if ($interaction->created_via)
                <span class="dos-pill" title="Logged through an AI connection">via {{ $interaction->created_via }}</span>
            @endif

            @if ($interaction->household_id)
                <span>· Household</span>
            @elseif ($showMember && $interaction->constituent)
                <span>· {{ $interaction->constituent->display_name }}</span>
            @endif

            @if ($interaction->type === InteractionType::Task)
                @if ($isOpenTask)
                    <span>· Due {{ $interaction->due_on?->format('M j, Y') ?? 'any time' }}</span>
                    @can(Ability::ManageConstituents)
                        {{ ($this->completeTaskAction)(['task' => $interaction->id]) }}
                    @endcan
                @else
                    <span>· Completed {{ $interaction->completed_at?->format('M j, Y') }}</span>
                @endif
            @endif
        </div>
    </div>
@endif
