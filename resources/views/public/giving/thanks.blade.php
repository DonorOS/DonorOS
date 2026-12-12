<x-public.layout :title="'Thank you · '.$organization" :heading="$organization">
    <div class="dos-card text-center">
        <div class="bg-rail text-accent mx-auto flex size-12 items-center justify-center rounded-full" aria-hidden="true">
            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5" /></svg>
        </div>
        <h1 class="dos-heading mt-4">Thank you</h1>
        <p class="text-ink-soft mt-3">
            Your gift to {{ $organization }} means a great deal. We are recording it now,
            and a receipt for your records will follow.
        </p>
        <p class="mt-6">
            <a class="dos-button-quiet" href="{{ route('giving.show', ['slug' => $page->slug]) }}">Back to {{ $page->title }}</a>
        </p>
    </div>
</x-public.layout>
