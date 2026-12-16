<x-public.layout :title="'Payment · '.$organization" :heading="$organization">
    <div class="dos-card text-center">
        @if ($isPaid)
            <h1 class="dos-heading">This gift has been paid</h1>
            <p class="text-ink-soft mt-3">
                Thank you. Nothing more is needed.
            </p>
        @else
            <h1 class="dos-heading">This payment page has ended</h1>
            <p class="text-ink-soft mt-3">
                A payment page stays open for a few minutes. Nothing was charged.
                To give, start again from the giving page.
            </p>
        @endif

        <p class="mt-6">
            <a class="dos-button-quiet" href="{{ route('giving.default') }}">Back to the giving page</a>
        </p>
    </div>
</x-public.layout>
