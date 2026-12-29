{{-- Opens and closes the assistant's panel, which is drawn at the end of the page. --}}
<button
    type="button"
    x-data="{ open: document.documentElement.classList.contains('dos-assistant-open') }"
    x-on:assistant-toggled.window="open = $event.detail"
    x-on:click="$dispatch('assistant-toggle')"
    x-bind:aria-expanded="open.toString()"
    aria-controls="assistant"
    class="dos-ask"
    data-assistant-button
>
    <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="size-5" />
    <span class="max-sm:sr-only">Ask</span>
</button>
