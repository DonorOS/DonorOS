@use(App\Enums\McpTier)

{{--
    Where a person approves an AI connection (RFC 003, section 1). The
    client's name is what it called itself when it registered: it is shown
    as text, and never trusted to be anything more.
--}}
<x-public.layout :title="'Connect '.$clientName.' · DonorOS'">
    <div class="dos-card">
        <h1 class="dos-heading">Connect {{ $clientName }} to {{ $organization }}</h1>
        <p class="text-ink-muted mt-2">
            {{ $clientName }} is asking to work in DonorOS as you, {{ $user->name }}.
            It will see only what your role, {{ $user->role->getLabel() }}, lets you see.
        </p>

        <form method="POST" action="{{ route('passport.authorizations.approve') }}" class="mt-6 space-y-5" data-consent-form>
            @csrf
            <input type="hidden" name="auth_token" value="{{ $authToken }}">

            <fieldset>
                <legend class="dos-label">What may {{ $clientName }} do?</legend>

                <div class="mt-2 space-y-2.5">
                    @foreach ($tiers as $tier)
                        <label class="dos-option">
                            <input type="radio" name="access" value="{{ $tier->value }}" @checked($loop->first)>
                            <span>
                                <span class="text-ink block font-semibold">
                                    {{ $tier === McpTier::Read ? 'Read only' : 'Read and draft' }}
                                </span>
                                <span class="text-ink-muted mt-0.5 block text-sm">
                                    @if ($tier === McpTier::Read)
                                        Search and summarize the records you can see. Changes nothing.
                                    @else
                                        Also add donors, update contact details, log notes, and stage unposted gift batches for you to review.
                                    @endif
                                </span>
                            </span>
                        </label>
                    @endforeach
                </div>

                @if ($draftRefusal !== null)
                    <p class="dos-hint" data-draft-refusal>Drafting is not offered. {{ $draftRefusal }}</p>
                @endif
            </fieldset>

            <div class="dos-notice">
                <p class="text-ink font-medium">Always yours to do</p>
                <p class="mt-1">
                    Posting gifts and batches, correcting the ledger, issuing receipts, charging or refunding,
                    and deciding who has access stay with people in DonorOS. No AI connection can reach them.
                </p>
            </div>

            <button class="dos-button" type="submit">Connect {{ $clientName }}</button>
        </form>

        <form method="POST" action="{{ route('passport.authorizations.deny') }}" class="mt-3">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button class="dos-button-quiet w-full" type="submit">Cancel</button>
        </form>

        @if ($returnsTo !== null)
            <p class="text-ink-muted mt-5 text-center text-sm">Afterward you will return to {{ $returnsTo }}.</p>
        @endif
    </div>

    <x-slot:footer>
        You can disconnect it at any time from AI Connections in DonorOS.
    </x-slot:footer>
</x-public.layout>
