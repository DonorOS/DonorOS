<x-public.layout :title="'Demo checkout · '.$organization" :heading="$organization">
    <div class="dos-card">
        <p class="text-ink-muted text-xs font-medium tracking-wide uppercase">Demo checkout</p>
        <h1 class="dos-heading mt-2 tabular-nums">{{ $amount }}</h1>
        <p class="text-ink-soft mt-1">{{ $checkout->description }}</p>

        <p class="dos-notice mt-6" role="status" data-demo-checkout>
            On a live installation, the payment provider's own page asks for the card here, and DonorOS never sees it.
            This demo takes no payment and asks for no card.
        </p>

        @if (session('demo_checkout_refused'))
            <p class="dos-notice-danger mt-4" role="alert">
                The gift could not be recorded. Sign in to the demo as an admin to see why, under Settings.
            </p>
        @endif

        <form method="POST" action="{{ route('demo.checkout.complete', ['session' => $checkout->id]) }}" class="mt-6">
            @csrf
            <button type="submit" class="dos-button">Complete the demo gift</button>
        </form>

        <p class="text-ink-muted mt-4 text-sm">
            Completing it records the gift in the demo's ledger, as an event from the provider would.
            Sign in to the demo to see it there.
        </p>

        <p class="mt-6 text-center">
            <a class="dos-button-quiet" href="{{ $checkout->cancelUrl }}">Go back without giving</a>
        </p>
    </div>
</x-public.layout>
