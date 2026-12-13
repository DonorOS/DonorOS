@props([
    'title',
    'heading' => null,
    'width' => 'max-w-xl',
])

@inject('demo', \App\Services\Demo\DemoMode::class)

{{--
    The page around everything outside the workspace: setup, an invitation,
    and the public giving pages. `heading` is the name shown above the card:
    the organization on a giving page, the DonorOS logo anywhere else.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @include('filament.app.icons')
    <link rel="stylesheet" href="{{ asset('fonts/filament/filament/inter/index.css') }}">
    @vite('resources/css/public.css')
    {{ $head ?? '' }}
</head>
<body class="min-h-screen">
    @if ($demo->isEnabled())
        {{-- A public demo says so on every page a visitor can open. --}}
        <p class="border-hairline bg-canvas text-ink-soft border-b px-4 py-1.5 text-center text-xs" role="note" data-demo-banner>
            <span class="text-ink font-medium">Public demo</span>
            <span aria-hidden="true">·</span>
            Sample data resets every {{ $demo::RESET_EVERY_HOURS }} hours. Nothing is emailed or charged
        </p>
    @endif

    <div class="mx-auto flex min-h-screen w-full {{ $width }} flex-col px-4 py-8 sm:py-12">
        <header class="mb-6 flex items-center justify-center sm:mb-8">
            @if (filled($heading))
                <p class="font-display text-ink text-center text-xl font-semibold tracking-tight">{{ $heading }}</p>
            @else
                <picture>
                    <source media="(prefers-color-scheme: dark)" srcset="{{ asset('brand/donoros-logo-dark-bg.svg') }}">
                    <img src="{{ asset('brand/donoros-logo.svg') }}" alt="DonorOS" width="150" height="29">
                </picture>
            @endif
        </header>

        <main class="flex-1">
            {{ $slot }}
        </main>

        @isset($footer)
            <footer class="text-ink-muted mt-8 text-center text-xs">
                {{ $footer }}
            </footer>
        @endisset
    </div>
    {{ $scripts ?? '' }}
</body>
</html>
