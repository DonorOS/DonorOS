<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToHome;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\Ability;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Avatars\InitialsAvatarProvider;
use App\Filament\Pages\Extensions;
use App\Filament\Search\WorkspaceSearchProvider;
use App\Http\Controllers\DepositSummaryController;
use App\Http\Controllers\ReceiptPdfController;
use App\Http\Controllers\ReceiptRunPacketController;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\RedirectToSetup;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Filament\Contracts\Plugin;
use Filament\Enums\ThemeMode;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class AppPanelProvider extends PanelProvider
{
    /**
     * Primary: Deep Forest. Shade 600, the button color, is #1B4D3E.
     *
     * @var array<int, string>
     */
    private const array DEEP_FOREST = [
        50 => 'oklch(0.975 0.012 168)',
        100 => 'oklch(0.945 0.024 168)',
        200 => 'oklch(0.885 0.042 168)',
        300 => 'oklch(0.79 0.062 168)',
        400 => 'oklch(0.7 0.076 169)',
        500 => 'oklch(0.47 0.07 170)',
        600 => 'oklch(0.382 0.06 170.3)',
        700 => 'oklch(0.335 0.053 170)',
        800 => 'oklch(0.29 0.045 170)',
        900 => 'oklch(0.25 0.038 170)',
        950 => 'oklch(0.19 0.028 171)',
    ];

    /**
     * Gray: warm stone, from Paper (50), the light canvas, to a near-neutral
     * charcoal (950), the dark one. Shade 500 is the lightest that sets text
     * on Paper, at 5.7 to 1.
     *
     * @var array<int, string>
     */
    private const array STONE = [
        50 => '#faf9f7',
        100 => '#f4f2ed',
        200 => '#e4e1da',
        300 => '#d2cdc2',
        400 => '#979185',
        500 => '#67625a',
        600 => '#545048',
        700 => '#423f39',
        800 => '#2f2d29',
        900 => '#1e1d1b',
        950 => '#141412',
    ];

    /**
     * Success: Deep Forest's hue, lighter, for what is posted, paid, or done.
     * The logo's Emerald is kept to the logo.
     *
     * @var array<int, string>
     */
    private const array LEDGER_GREEN = [
        50 => 'oklch(0.975 0.012 162)',
        100 => 'oklch(0.945 0.028 162)',
        200 => 'oklch(0.89 0.05 162)',
        300 => 'oklch(0.81 0.075 162)',
        400 => 'oklch(0.73 0.09 162)',
        500 => 'oklch(0.61 0.095 162)',
        600 => 'oklch(0.515 0.085 162)',
        700 => 'oklch(0.445 0.072 162)',
        800 => 'oklch(0.38 0.06 162)',
        900 => 'oklch(0.33 0.05 162)',
        950 => 'oklch(0.235 0.034 163)',
    ];

    /**
     * Info: the blue-gray of ruled paper, for what is only a fact, such as a
     * campaign's name or a soft credit.
     *
     * @var array<int, string>
     */
    private const array RULED_BLUE = [
        50 => 'oklch(0.975 0.006 240)',
        100 => 'oklch(0.945 0.012 240)',
        200 => 'oklch(0.89 0.022 240)',
        300 => 'oklch(0.81 0.034 240)',
        400 => 'oklch(0.72 0.044 240)',
        500 => 'oklch(0.59 0.05 240)',
        600 => 'oklch(0.49 0.048 241)',
        700 => 'oklch(0.425 0.043 242)',
        800 => 'oklch(0.365 0.036 243)',
        900 => 'oklch(0.31 0.029 244)',
        950 => 'oklch(0.23 0.021 245)',
    ];

    /**
     * Warning: Warm Oak. Shade 500 is #B07D52.
     *
     * @var array<int, string>
     */
    private const array WARM_OAK = [
        50 => 'oklch(0.975 0.012 65)',
        100 => 'oklch(0.945 0.025 65)',
        200 => 'oklch(0.895 0.045 63)',
        300 => 'oklch(0.82 0.065 62)',
        400 => 'oklch(0.75 0.08 61)',
        500 => 'oklch(0.631 0.086 60.4)',
        600 => 'oklch(0.53 0.082 58)',
        700 => 'oklch(0.46 0.072 56)',
        800 => 'oklch(0.4 0.06 55)',
        900 => 'oklch(0.34 0.05 54)',
        950 => 'oklch(0.25 0.038 53)',
    ];

    /**
     * Danger: brick, for what failed, was voided, or cannot be undone.
     *
     * @var array<int, string>
     */
    private const array BRICK = [
        50 => 'oklch(0.975 0.01 28)',
        100 => 'oklch(0.945 0.025 28)',
        200 => 'oklch(0.89 0.05 28)',
        300 => 'oklch(0.815 0.085 28)',
        400 => 'oklch(0.73 0.12 28)',
        500 => 'oklch(0.58 0.145 28)',
        600 => 'oklch(0.5 0.14 28)',
        700 => 'oklch(0.44 0.122 28)',
        800 => 'oklch(0.38 0.1 28)',
        900 => 'oklch(0.33 0.08 28)',
        950 => 'oklch(0.24 0.055 28)',
    ];

    private const string SANS_FILE = 'node_modules/@fontsource-variable/ibm-plex-sans/files/ibm-plex-sans-latin-wght-normal.woff2';

    public function panel(Panel $panel): Panel
    {
        // The three faces are bundled by Vite from the theme stylesheet and
        // served by the application. The local provider is named for each,
        // because Filament otherwise asks a third-party font CDN for it.
        $panel
            ->default()
            ->id('app')
            ->path('')
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->brandName('DonorOS')
            ->brandLogo(fn (): string => asset('brand/donoros-logo.svg'))
            ->darkModeBrandLogo(fn (): string => asset('brand/donoros-logo-dark-bg.svg'))
            ->brandLogoHeight('1.6rem')
            ->favicon(fn (): string => asset('favicon.svg'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.app.icons'))
            ->viteTheme('resources/css/filament/app/theme.css')
            ->font('IBM Plex Sans Variable', provider: LocalFontProvider::class, preload: fn (): array => [Vite::asset(self::SANS_FILE)])
            ->monoFont('IBM Plex Mono', provider: LocalFontProvider::class)
            ->serifFont('Source Serif 4 Variable', provider: LocalFontProvider::class)
            ->colors([
                'primary' => self::DEEP_FOREST,
                'gray' => self::STONE,
                'success' => self::LEDGER_GREEN,
                'info' => self::RULED_BLUE,
                'warning' => self::WARM_OAK,
                'danger' => self::BRICK,
            ])
            ->darkMode()
            ->defaultThemeMode(ThemeMode::Light)
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(Width::ScreenTwoExtraLarge)
            ->globalSearch(WorkspaceSearchProvider::class)
            ->globalSearchKeyBindings(['mod+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn (): string => Blade::render('@livewire(\App\Livewire\QuickGift::class)'),
            )
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->authenticatedRoutes(function (): void {
                Route::middleware('can:'.Ability::ManageGifts->value)->group(function (): void {
                    Route::get('/receipts/{receipt}/pdf', ReceiptPdfController::class)->name('receipts.pdf');
                    Route::get('/receipt-runs/{run}/packet', ReceiptRunPacketController::class)->name('receipt-runs.packet');
                    Route::get('/gift-batches/{batch}/deposit-summary', DepositSummaryController::class)->name('gift-batches.deposit-summary');
                });
            })
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\Filament\Clusters')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // Where an extension lists a destination of its own: below the core's, and above any other group.
            ->navigationGroups([Extensions::NAVIGATION_GROUP])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                // Before the sign-in check, which the framework runs ahead of
                // everything listed after it.
                RedirectToSetup::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ], isPersistent: true);

        return $this->withExtensions($panel);
    }

    /**
     * Add what each enabled extension brings to the panel: its plugin, its
     * Home widgets, and the components of its profile sections. One that
     * throws is set aside, and the panel is built without it.
     */
    private function withExtensions(Panel $panel): Panel
    {
        $extensions = app(ExtensionRegistry::class);
        $problems = app(ExtensionProblems::class);

        $plugins = $extensions->gather(DonorOSExtension::class, fn (DonorOSExtension $extension): ?Plugin => $extension->filamentPlugin());

        foreach ($plugins as $slug => $plugin) {
            if ($plugin !== null) {
                $problems->attempt($slug, fn () => $panel->plugin($plugin));
            }
        }

        $widgets = $extensions->gather(ContributesToHome::class, fn (ContributesToHome $extension): array => $extension->homeWidgets());

        foreach ($widgets as $added) {
            $panel->widgets($added);
        }

        $components = $extensions->gather(ContributesToConstituentProfile::class, fn (ContributesToConstituentProfile $extension): array => array_map(
            fn (ProfileSection $section): string => $section->component,
            $extension->profileSections(),
        ));

        foreach ($components as $added) {
            $panel->livewireComponents($added);
        }

        return $panel;
    }
}
