@php
    use App\Enums\TributeType;
    use App\Http\Requests\StartGivingCheckoutRequest;

    $isMonthly = $page->allow_recurring && old('frequency') === 'monthly';
    $hasTribute = filled(old('tribute_name')) || $errors->has('tribute_name');
    $hasAddress = filled(old('address_line1')) || $errors->hasAny(['address_line1', 'address_city', 'address_region', 'address_postal_code', 'address_country']);
@endphp

<x-public.layout :title="$page->title.' · '.$organization" :heading="$organization">
    @if ($isPreview)
        <p class="dos-notice mb-4" data-preview>
            This page is not published. Only staff can see it, and it cannot take a gift yet.
        </p>
    @endif

    <div class="dos-card">
        <h1 class="dos-heading">{{ $page->title }}</h1>

        @if (filled($page->intro))
            <div class="text-ink-soft mt-3 space-y-3">
                @foreach (preg_split('/\R{2,}/', trim($page->intro)) ?: [] as $paragraph)
                    <p>{!! nl2br(e($paragraph)) !!}</p>
                @endforeach
            </div>
        @endif

        @if (! $isAccepting || session('giving_unavailable'))
            <p class="dos-notice mt-6" role="status" data-not-configured>
                @if ($isAccepting)
                    Online giving is not available right now. Nothing was charged. Please try again in a few minutes.
                @else
                    Online giving is not configured yet. Please check back soon, or contact {{ $organization }} about other ways to give.
                @endif
            </p>
        @endif

        @if ($wasCanceled)
            <p class="dos-notice mt-6" role="status">No payment was made. You can give whenever you are ready.</p>
        @endif

        @if ($isAccepting)
            <form
                method="POST"
                action="{{ route('giving.checkout', ['slug' => $page->slug]) }}"
                class="mt-6 space-y-7"
                novalidate
                data-giving-form
                data-fee-basis-points="{{ $fees->basisPoints }}"
                data-fee-fixed-cents="{{ $fees->fixedCents }}"
                data-symbol="{{ $symbol }}"
            >
                @csrf

                {{-- Left empty by a person, who never sees it, and filled in by a program that fills in every field. --}}
                <div hidden aria-hidden="true">
                    <label for="{{ \App\Http\Requests\StartGivingCheckoutRequest::LEFT_EMPTY }}">Leave this field empty</label>
                    <input id="{{ \App\Http\Requests\StartGivingCheckoutRequest::LEFT_EMPTY }}" name="{{ \App\Http\Requests\StartGivingCheckoutRequest::LEFT_EMPTY }}" type="text" value="" autocomplete="off" tabindex="-1">
                </div>

                @error('gift')
                    <p class="dos-notice-danger" role="alert">{{ $message }}</p>
                @enderror

                @error(\App\Http\Requests\StartGivingCheckoutRequest::LEFT_EMPTY)
                    <p class="dos-notice-danger" role="alert">{{ $message }}</p>
                @enderror

                @if ($page->allow_recurring)
                    <fieldset>
                        <legend class="dos-label">How often</legend>
                        <div class="grid grid-cols-2 gap-2">
                            <label class="dos-choice">
                                <input type="radio" name="frequency" value="once" @checked(! $isMonthly)>
                                One-time
                            </label>
                            <label class="dos-choice">
                                <input type="radio" name="frequency" value="monthly" @checked($isMonthly)>
                                Monthly
                            </label>
                        </div>
                    </fieldset>
                @else
                    <input type="hidden" name="frequency" value="once">
                @endif

                <fieldset>
                    <legend class="dos-label">Amount</legend>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach ($amounts as $value => $label)
                            <label class="dos-choice">
                                <input type="radio" name="amount" value="{{ $value }}" @checked($chosen === (string) $value)>
                                {{ $label }}
                            </label>
                        @endforeach
                        <label class="dos-choice">
                            <input type="radio" name="amount" value="{{ StartGivingCheckoutRequest::OTHER_AMOUNT }}" @checked($chosen === StartGivingCheckoutRequest::OTHER_AMOUNT)>
                            Other
                        </label>
                    </div>

                    <div class="mt-3" data-custom-amount @if ($chosen !== StartGivingCheckoutRequest::OTHER_AMOUNT) hidden @endif>
                        <label class="dos-label" for="custom_amount">Other amount</label>
                        <div class="relative">
                            <span class="text-ink-muted pointer-events-none absolute inset-y-0 left-3.5 flex items-center">{{ $symbol }}</span>
                            <input class="dos-input pl-8 tabular-nums" id="custom_amount" name="custom_amount" type="text" inputmode="decimal" autocomplete="off"
                                value="{{ old('custom_amount') }}" placeholder="0.00"
                                @error('custom_amount') aria-invalid="true" aria-describedby="custom_amount-error" @enderror>
                        </div>
                        @error('custom_amount')
                            <p class="dos-error" id="custom_amount-error">{{ $message }}</p>
                        @enderror
                    </div>
                    @error('amount')
                        <p class="dos-error">{{ $message }}</p>
                    @enderror
                </fieldset>

                @if ($funds->count() > 1)
                    <div>
                        <label class="dos-label" for="fund_id">Where your gift goes</label>
                        <select class="dos-input" id="fund_id" name="fund_id">
                            @foreach ($funds as $fund)
                                <option value="{{ $fund->id }}" @selected((int) old('fund_id', $suggestedFund?->id) === $fund->id)>{{ $fund->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @elseif ($page->fund_id !== null && $funds->isNotEmpty())
                    <p class="text-ink-muted text-sm">Your gift supports the {{ $funds->first()->name }}.</p>
                @endif

                <fieldset class="space-y-4">
                    <legend class="dos-label">Your details</legend>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="dos-label" for="first_name">First name</label>
                            <input class="dos-input" id="first_name" name="first_name" type="text" autocomplete="given-name" value="{{ old('first_name') }}" required
                                @error('first_name') aria-invalid="true" aria-describedby="first_name-error" @enderror>
                            @error('first_name')
                                <p class="dos-error" id="first_name-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label class="dos-label" for="last_name">Last name</label>
                            <input class="dos-input" id="last_name" name="last_name" type="text" autocomplete="family-name" value="{{ old('last_name') }}" required
                                @error('last_name') aria-invalid="true" aria-describedby="last_name-error" @enderror>
                            @error('last_name')
                                <p class="dos-error" id="last_name-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                    <div>
                        <label class="dos-label" for="email">Email</label>
                        <input class="dos-input" id="email" name="email" type="email" autocomplete="email" value="{{ old('email') }}" required
                            @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                        @error('email')
                            <p class="dos-error" id="email-error">{{ $message }}</p>
                        @else
                            <p class="dos-hint">So that we can send your receipt.</p>
                        @enderror
                    </div>
                </fieldset>

                <details class="border-hairline rounded-lg border px-4 py-3" @if ($hasAddress) open @endif>
                    <summary class="text-ink cursor-pointer text-sm font-medium">Add a mailing address <span class="text-ink-muted font-normal">(optional)</span></summary>
                    <div class="mt-4 space-y-4">
                        <div>
                            <label class="dos-label" for="address_line1">Street address</label>
                            <input class="dos-input" id="address_line1" name="address_line1" type="text" autocomplete="address-line1" value="{{ old('address_line1') }}"
                                @error('address_line1') aria-invalid="true" @enderror>
                            @error('address_line1')
                                <p class="dos-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label class="dos-label" for="address_line2">Apartment, suite, or unit</label>
                            <input class="dos-input" id="address_line2" name="address_line2" type="text" autocomplete="address-line2" value="{{ old('address_line2') }}">
                        </div>
                        <div class="grid gap-4 sm:grid-cols-3">
                            <div>
                                <label class="dos-label" for="address_city">City</label>
                                <input class="dos-input" id="address_city" name="address_city" type="text" autocomplete="address-level2" value="{{ old('address_city') }}"
                                    @error('address_city') aria-invalid="true" @enderror>
                                @error('address_city')
                                    <p class="dos-error">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label class="dos-label" for="address_region">State</label>
                                <input class="dos-input" id="address_region" name="address_region" type="text" autocomplete="address-level1" value="{{ old('address_region') }}"
                                    @error('address_region') aria-invalid="true" @enderror>
                                @error('address_region')
                                    <p class="dos-error">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label class="dos-label" for="address_postal_code">Postal code</label>
                                <input class="dos-input" id="address_postal_code" name="address_postal_code" type="text" autocomplete="postal-code" value="{{ old('address_postal_code') }}"
                                    @error('address_postal_code') aria-invalid="true" @enderror>
                                @error('address_postal_code')
                                    <p class="dos-error">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                        <input type="hidden" name="address_country" value="{{ old('address_country', 'US') }}">
                    </div>
                </details>

                <details class="border-hairline rounded-lg border px-4 py-3" @if ($hasTribute) open @endif>
                    <summary class="text-ink cursor-pointer text-sm font-medium">Dedicate this gift <span class="text-ink-muted font-normal">(optional)</span></summary>
                    <div class="mt-4 space-y-4">
                        <div class="grid grid-cols-2 gap-2">
                            @foreach (TributeType::cases() as $type)
                                <label class="dos-choice text-sm">
                                    <input type="radio" name="tribute_type" value="{{ $type->value }}" @checked(old('tribute_type', TributeType::InHonorOf->value) === $type->value)>
                                    {{ $type->getLabel() }}
                                </label>
                            @endforeach
                        </div>
                        <div>
                            <label class="dos-label" for="tribute_name">Their name</label>
                            <input class="dos-input" id="tribute_name" name="tribute_name" type="text" value="{{ old('tribute_name') }}"
                                @error('tribute_name') aria-invalid="true" @enderror>
                            @error('tribute_name')
                                <p class="dos-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </details>

                @if ($page->allow_fee_coverage)
                    <label class="text-ink-soft flex items-start gap-3 text-sm">
                        <input class="accent-action mt-0.5 size-4 shrink-0" type="checkbox" name="cover_fees" value="1" @checked(old('cover_fees'))>
                        <span>
                            Add <span class="text-ink font-semibold tabular-nums" data-fee>{{ $fee }}</span>
                            to cover card processing, so that {{ $organization }} receives my whole gift.
                        </span>
                    </label>
                @endif

                <div>
                    <button class="dos-button" type="submit">
                        <span data-submit-label>Continue to payment</span>
                    </button>
                    <p class="text-ink-muted mt-3 text-center text-xs">
                        @if ($isDemo)
                            This is a demo. The next page asks for no card and takes no payment.
                        @else
                            You will enter your payment details on {{ $gateway }}'s secure page. {{ $organization }} never sees your card number.
                        @endif
                    </p>
                </div>
            </form>
        @endif
    </div>

    @if ($isAccepting)
        <x-slot:scripts>
            <script>
                // Shows the fee and the total as the donor chooses. Amounts are
                // whole cents throughout, and the server works them out again.
                (() => {
                    const form = document.querySelector('[data-giving-form]');

                    if (! form) {
                        return;
                    }

                    const basisPoints = Number(form.dataset.feeBasisPoints);
                    const fixedCents = Number(form.dataset.feeFixedCents);
                    const symbol = form.dataset.symbol;
                    const custom = form.querySelector('[data-custom-amount]');
                    const customInput = form.querySelector('#custom_amount');
                    const feeLabel = form.querySelector('[data-fee]');
                    const submitLabel = form.querySelector('[data-submit-label]');

                    const format = (cents) => symbol
                        + Math.floor(cents / 100).toLocaleString('en-US')
                        + '.' + String(cents % 100).padStart(2, '0');

                    const parse = (text) => {
                        const match = /^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(text.replace(/[\s,$]/g, ''));

                        return match ? Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0')) : 0;
                    };

                    const feeFor = (cents) => {
                        if (cents <= 0 || basisPoints >= 10000) {
                            return 0;
                        }

                        const kept = 10000 - basisPoints;

                        return Math.max(0, Math.floor(((cents + fixedCents) * 10000 + kept - 1) / kept) - cents);
                    };

                    const update = () => {
                        const data = new FormData(form);
                        const choice = data.get('amount');
                        const isOther = choice === 'other';
                        const cents = isOther ? parse(String(data.get('custom_amount') || '')) : Number(choice || 0);
                        const fee = feeFor(cents);
                        const total = cents + (data.get('cover_fees') ? fee : 0);

                        custom.hidden = ! isOther;

                        if (feeLabel) {
                            feeLabel.textContent = format(fee);
                        }

                        submitLabel.textContent = total > 0
                            ? 'Give ' + format(total) + (data.get('frequency') === 'monthly' ? ' monthly' : '')
                            : 'Continue to payment';
                    };

                    form.addEventListener('input', update);
                    form.addEventListener('change', (event) => {
                        update();

                        if (event.target.name === 'amount' && event.target.value === 'other') {
                            customInput.focus();
                        }
                    });

                    update();
                })();
            </script>
        </x-slot:scripts>
    @endif
</x-public.layout>
