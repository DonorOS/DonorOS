<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToHome;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\Ability;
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
        400 => 'oklch(0.64 0.076 169)',
        500 => 'oklch(0.47 0.07 170)',
        600 => 'oklch(0.382 0.06 170.3)',
        700 => 'oklch(0.335 0.053 170)',
        800 => 'oklch(0.29 0.045 170)',
        900 => 'oklch(0.25 0.038 170)',
        950 => 'oklch(0.19 0.028 171)',
    ];

    /**
     * Gray: cool slate through Slate Ink (800, #1E293B) to Obsidian
     * (950, #0F1412), which is the dark canvas.
     *
     * @var array<int, string>
     */
    private const array SLATE_INK = [
        50 => 'oklch(0.984 0.003 247.9)',
        100 => 'oklch(0.968 0.007 247.9)',
        200 => 'oklch(0.929 0.013 255.5)',
        300 => 'oklch(0.869 0.022 252.9)',
        400 => 'oklch(0.704 0.04 256.8)',
        500 => 'oklch(0.554 0.046 257.4)',
        600 => 'oklch(0.446 0.043 257.3)',
        700 => 'oklch(0.372 0.04 258)',
        800 => 'oklch(0.279 0.037 260)',
        900 => 'oklch(0.225 0.009 172)',
        950 => 'oklch(0.185 0.009 169.2)',
    ];

    /**
     * Success: the green of the logo's chip. Shade 600 is Emerald
     * (#0E9A67), for light surfaces. Shade 400 is Bright Emerald
     * (#2BC48A), for dark surfaces.
     *
     * @var array<int, string>
     */
    private const array EMERALD = [
        50 => 'oklch(0.979 0.021 164.5)',
        100 => 'oklch(0.952 0.047 164.5)',
        200 => 'oklch(0.905 0.085 164)',
        300 => 'oklch(0.845 0.122 163.5)',
        400 => 'oklch(0.73 0.15 161.9)',
        500 => 'oklch(0.668 0.139 161.9)',
        600 => 'oklch(0.6071 0.1331 160.65)',
        700 => 'oklch(0.515 0.112 161.5)',
        800 => 'oklch(0.432 0.091 162)',
        900 => 'oklch(0.376 0.075 162.5)',
        950 => 'oklch(0.262 0.05 163)',
    ];

    /**
     * Info: Fresh Sage. Shade 600 is #4E7A66.
     *
     * @var array<int, string>
     */
    private const array FRESH_SAGE = [
        50 => 'oklch(0.975 0.008 164)',
        100 => 'oklch(0.945 0.017 164)',
        200 => 'oklch(0.89 0.03 164)',
        300 => 'oklch(0.81 0.044 164)',
        400 => 'oklch(0.69 0.055 164)',
        500 => 'oklch(0.6 0.058 164)',
        600 => 'oklch(0.541 0.058 164.1)',
        700 => 'oklch(0.46 0.05 164)',
        800 => 'oklch(0.39 0.042 164)',
        900 => 'oklch(0.33 0.035 164)',
        950 => 'oklch(0.24 0.026 164)',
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
        400 => 'oklch(0.72 0.08 61)',
        500 => 'oklch(0.631 0.086 60.4)',
        600 => 'oklch(0.55 0.082 58)',
        700 => 'oklch(0.47 0.072 56)',
        800 => 'oklch(0.4 0.06 55)',
        900 => 'oklch(0.34 0.05 54)',
        950 => 'oklch(0.25 0.038 53)',
    ];

    public function panel(Panel $panel): Panel
    {
        // Body text is Filament's bundled, self-hosted Inter. Calling font()
        // would switch it to a third-party font CDN. The display and mono
        // faces are bundled by Vite from the theme stylesheet.
        $panel
            ->default()
            ->id('app')
            ->path('')
            ->login()
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->brandName('DonorOS')
            ->brandLogo(fn (): string => asset('brand/donoros-logo.svg'))
            ->darkModeBrandLogo(fn (): string => asset('brand/donoros-logo-dark-bg.svg'))
            ->brandLogoHeight('1.6rem')
            ->favicon(fn (): string => asset('favicon.svg'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.app.icons'))
            ->viteTheme('resources/css/filament/app/theme.css')
            ->colors([
                'primary' => self::DEEP_FOREST,
                'gray' => self::SLATE_INK,
                'success' => self::EMERALD,
                'info' => self::FRESH_SAGE,
                'warning' => self::WARM_OAK,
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
