<x-filament-panels::page>
    {{ $this->content }}

    {{-- What enabled extensions add --}}
    @if ($extensionSections !== [])
        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ($extensionSections as $key => $section)
                <section class="dos-card flex flex-col gap-3 p-5" aria-labelledby="extension-{{ $key }}-heading" data-extension-section="{{ $key }}">
                    <h2 id="extension-{{ $key }}-heading" class="dos-eyebrow">{{ $section['heading'] }}</h2>

                    {{ $section['body'] }}
                </section>
            @endforeach
        </div>
    @endif
</x-filament-panels::page>
