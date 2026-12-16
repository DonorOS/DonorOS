<x-public.layout :title="'Payment · '.$organization" :heading="$organization">
    <div class="dos-card">
        <p class="text-ink-muted text-xs font-medium tracking-wide uppercase">Your gift</p>
        <h1 class="dos-heading mt-2 tabular-nums">{{ $amount }}</h1>
        <p class="text-ink-soft mt-1">{{ $description }}</p>

        <p class="text-ink-soft mt-6">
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
