<x-public.layout :title="'Payment · '.$organization" :heading="$organization">
    <div class="dos-card">
        <p class="text-ink-muted text-xs font-medium tracking-wide uppercase">Your gift</p>
        <h1 class="dos-heading mt-2 tabular-nums">{{ $amount }}@if ($repeats !== null) <span class="text-ink-soft text-base font-normal">{{ $repeats }}</span>@endif</h1>
        <p class="text-ink-soft mt-1">{{ $description }}</p>

        @if ($repeats !== null)
            {{-- Authorize.net's page takes the first payment and says nothing of the rest, so it is said here. --}}
            <p class="text-ink mt-6" data-repeats>
                This gift repeats. Your card is charged {{ $amount }} today and then {{ $amount }} {{ $repeats }}, until you ask {{ $organization }} to stop.
            </p>
        @endif

        <p class="text-ink-soft {{ $repeats === null ? 'mt-6' : 'mt-3' }}">
            Your card is entered on the next page, which is Authorize.net's secure payment page. {{ $organization }} never sees the card number.
        </p>

        {{-- Authorize.net's page is opened by posting the form token. No field of this site's goes with it. --}}
        <form method="POST" action="{{ $paymentPage }}" class="mt-6" data-hand-off="{{ $reference }}">
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit" class="dos-button">Continue to payment</button>
        </form>

        <p class="mt-6 text-center">
            <a class="dos-button-quiet" href="{{ $cancelUrl }}">Go back without giving</a>
        </p>
    </div>

    <x-slot:scripts>
        {{-- Sends the donor on at once, the first time only: a donor who comes back to this page is not sent away again. --}}
        <script>
            (function () {
                var form = document.querySelector('[data-hand-off]');

                if (!form) {
                    return;
                }

                try {
                    var key = 'donoros-hand-off-' + form.getAttribute('data-hand-off');

                    if (window.sessionStorage.getItem(key)) {
                        return;
                    }

                    window.sessionStorage.setItem(key, '1');
                } catch (error) {
                    return;
                }

                form.submit();
            })();
        </script>
    </x-slot:scripts>
</x-public.layout>
