<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Avatars\InitialsAvatarProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class AppPanelProvider extends PanelProvider
{
    /**
     * The primary accent: a deep forest green.
     *
     * @var array<int, string>
     */
    private const array FOREST_GREEN = [
        50 => 'oklch(0.975 0.012 158)',
        100 => 'oklch(0.945 0.026 158)',
        200 => 'oklch(0.89 0.048 158)',
        300 => 'oklch(0.8 0.075 158)',
        400 => 'oklch(0.66 0.098 158)',
        500 => 'oklch(0.52 0.1 158)',
        600 => 'oklch(0.44 0.09 158)',
        700 => 'oklch(0.38 0.078 158)',
        800 => 'oklch(0.325 0.065 158)',
        900 => 'oklch(0.28 0.053 158)',
        950 => 'oklch(0.2 0.038 158)',
    ];

    public function panel(Panel $panel): Panel
    {
        // The typeface is Filament's bundled, self-hosted Inter. Calling
        // font() would switch it to a third-party font CDN.
        return $panel
            ->default()
            ->id('app')
            ->path('')
            ->login()
            ->brandName('DonorOS')
            ->viteTheme('resources/css/filament/app/theme.css')
            ->colors([
                'primary' => self::FOREST_GREEN,
                'gray' => Color::Gray,
            ])
            ->darkMode()
            ->sidebarCollapsibleOnDesktop()
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
