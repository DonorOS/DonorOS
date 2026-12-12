<x-filament-panels::page>
    <ul class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @foreach ($views as $view)
            <li>
                <a href="{{ $view['url'] }}" class="dos-card hover:ring-primary-600/40 flex h-full flex-col gap-3 p-5 transition">
                    <div class="flex items-start justify-between gap-3">
                        <span class="bg-primary-600/8 text-primary-600 dark:text-primary-300 flex size-9 items-center justify-center rounded-lg dark:bg-white/8">
                            <x-filament::icon :icon="$view['icon']" class="size-5" />
                        </span>
                        <span class="dos-figure text-2xl">{{ number_format($view['count']) }}</span>
                    </div>

                    <div class="flex flex-col gap-1">
                        <h2 class="font-display text-ink text-base font-semibold">{{ $view['title'] }}</h2>
                        <p class="text-ink-muted text-sm">{{ $view['description'] }}</p>
                    </div>
                </a>
            </li>
        @endforeach
    </ul>
</x-filament-panels::page>
