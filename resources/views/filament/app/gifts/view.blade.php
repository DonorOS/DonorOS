<x-filament-panels::page>
    {{ $this->content }}

    {{-- What enabled extensions add, each a card like the gift's own --}}
    @foreach ($extensionSections as $key => $section)
        <x-filament::section :heading="$section['heading']" data-extension-section="{{ $key }}">
            {{ $section['body'] }}
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
