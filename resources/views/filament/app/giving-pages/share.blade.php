{{-- A giving page's address and a button to paste into a website. --}}
<div class="flex flex-col gap-5 text-sm">
    <div class="flex flex-col gap-2" x-data="{ copied: false }">
        <label for="giving-page-url" class="text-ink font-medium">Address</label>
        <div class="flex items-center gap-2">
            <x-filament::input.wrapper class="min-w-0 flex-1">
                <x-filament::input
                    id="giving-page-url"
                    type="text"
                    readonly
                    :value="$url"
                    class="font-mono"
                    x-ref="value"
                    x-on:focus="$el.select()"
                />
            </x-filament::input.wrapper>
            <x-filament::button
                color="gray"
                x-on:click="$refs.value.select(); window.navigator.clipboard?.writeText($refs.value.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
            >
                <span x-show="! copied">Copy</span>
                <span x-show="copied" x-cloak>Copied</span>
            </x-filament::button>
            <x-filament::button tag="a" color="gray" :href="$url" target="_blank" rel="noopener">Open</x-filament::button>
        </div>
    </div>

    <div class="flex flex-col gap-2" x-data="{ copied: false }">
        <label for="giving-page-snippet" class="text-ink font-medium">Button for your website</label>
        <p class="text-ink-muted">Paste this where the button should appear. It opens the giving page.</p>
        <textarea
            id="giving-page-snippet"
            readonly
            rows="4"
            class="border-hairline text-ink-soft w-full rounded-lg border bg-transparent p-3 font-mono text-xs"
            x-ref="value"
            x-on:focus="$el.select()"
        >{{ $snippet }}</textarea>
        <div>
            <x-filament::button
                color="gray"
                x-on:click="$refs.value.select(); window.navigator.clipboard?.writeText($refs.value.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
            >
                <span x-show="! copied">Copy</span>
                <span x-show="copied" x-cloak>Copied</span>
            </x-filament::button>
        </div>
    </div>
</div>
