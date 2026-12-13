<x-public.layout :title="'Demo checkout · '.$organization" :heading="$organization">
    <div class="dos-card text-center">
        <h1 class="dos-heading">This checkout has ended</h1>
        <p class="text-ink-soft mt-3">
            A demo checkout stays open for thirty minutes, and ends when the demo's data is reset.
            Nothing was charged.
        </p>
        <p class="mt-6">
            <a class="dos-button-quiet" href="{{ route('giving.default') }}">Back to the giving page</a>
        </p>
    </div>
</x-public.layout>
