{{--
    A value to copy: an address, a command, or a message. A command or a
    message keeps its lines; an address stays on one.
--}}
@props([
    'value',
    'label' => null,
    'multiline' => false,
    'mono' => true,
])

<div {{ $attributes->class(['flex flex-col gap-1.5']) }} x-data="{ copied: false }">
    @if ($label)
        <span class="dos-eyebrow">{{ $label }}</span>
    @endif

    <div class="flex items-start gap-2">
        @if ($multiline)
            <pre
                x-ref="value"
                @class([
                    'ring-hairline text-ink min-w-0 flex-1 overflow-x-auto rounded-lg bg-gray-950/3 px-3 py-2 text-sm whitespace-pre-wrap ring-1 dark:bg-white/5',
                    'font-mono text-[0.8125rem]' => $mono,
                    'font-sans' => ! $mono,
                ])
            >{{ $value }}</pre>
        @else
            <x-filament::input.wrapper class="min-w-0 flex-1">
                <x-filament::input
                    type="text"
                    readonly
                    :value="$value"
                    @class(['font-mono' => $mono])
                    x-ref="value"
                    x-on:focus="$el.select()"
                />
            </x-filament::input.wrapper>
        @endif

        <x-filament::button
            color="gray"
            size="sm"
            class="shrink-0"
            x-on:click="window.navigator.clipboard?.writeText($refs.value.value ?? $refs.value.textContent).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
        >
            <span x-show="! copied">Copy</span>
            <span x-show="copied" x-cloak>Copied</span>
        </x-filament::button>
    </div>
</div>
