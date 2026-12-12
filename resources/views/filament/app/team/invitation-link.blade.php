{{-- The link an invited user follows, shown for an admin to copy. --}}
<div class="flex flex-col gap-2 text-sm" x-data="{ copied: false }">
    <div class="flex items-center gap-2">
        <x-filament::input.wrapper class="min-w-0 flex-1">
            <x-filament::input
                type="text"
                readonly
                :value="$url"
                class="font-mono"
                x-ref="value"
                x-on:focus="$el.select()"
                data-invitation-link
            />
        </x-filament::input.wrapper>
        <x-filament::button
            color="gray"
            x-on:click="$refs.value.select(); window.navigator.clipboard?.writeText($refs.value.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
        >
            <span x-show="! copied">Copy</span>
            <span x-show="copied" x-cloak>Copied</span>
        </x-filament::button>
    </div>
    <p class="text-ink-muted">Works until {{ $expires->format('F j, Y') }}, or until it is used.</p>
</div>
