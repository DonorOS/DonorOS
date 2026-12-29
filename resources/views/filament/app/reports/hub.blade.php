<x-filament-panels::page>
    <ul class="grid gap-4 sm:grid-cols-2 page-xl:grid-cols-3">
        @foreach ($views as $view)
            <li>
                <a href="{{ $view['url'] }}" class="dos-card hover:ring-primary-600/40 flex h-full flex-col gap-3 p-5 transition">
                    <div class="flex items-start justify-between gap-3">
                        <span class="dos-tile">
                            <x-filament::icon :icon="$view['icon']" class="size-5" />
                        </span>
                        <livewire:view-count :view="$view['class']" :key="$view['class']" />
                    </div>

                    <div class="flex flex-col gap-1">
                        <h2 class="font-display text-ink text-base font-semibold">{{ $view['title'] }}</h2>
                        <p class="text-ink-muted text-sm">{{ $view['description'] }}</p>
                    </div>
                </a>
            </li>
        @endforeach

        {{-- What enabled extensions add --}}
        @foreach ($extensionCards as $card)
            <li data-extension-report="{{ $card['key'] }}">
                <a href="{{ $card['url'] }}" class="dos-card hover:ring-primary-600/40 flex h-full flex-col gap-3 p-5 transition">
                    <span class="dos-tile">
                        <x-filament::icon :icon="$card['icon']" class="size-5" />
                    </span>

                    <div class="flex flex-col gap-1">
                        <h2 class="font-display text-ink text-base font-semibold">{{ $card['title'] }}</h2>
                        <p class="text-ink-muted text-sm">{{ $card['description'] }}</p>
                    </div>
                </a>
            </li>
        @endforeach
    </ul>
</x-filament-panels::page>
