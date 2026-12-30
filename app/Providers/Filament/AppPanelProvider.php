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
use App\Filament\Auth\TwoStepProviders;
use App\Filament\Avatars\InitialsAvatarProvider;
use App\Filament\Pages\Extensions;
use App\Filament\Pages\SignInSecurity;
use App\Filament\Search\WorkspaceSearchProvider;
use App\Http\Controllers\DataHealthExportController;
use App\Http\Controllers\DepositSummaryController;
use App\Http\Controllers\ReceiptPdfController;
use App\Http\Controllers\ReceiptRunPacketController;
use App\Http\Controllers\ViewExportController;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\RedirectToSetup;
use App\Http\Middleware\RequireTwoStepSignIn;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Auth\TwoStepSignIn;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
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
        400 => 'oklch(0.7 0.076 169)',
        500 => 'oklch(0.47 0.07 170)',
        600 => 'oklch(0.382 0.06 170.3)',
        700 => 'oklch(0.335 0.053 170)',
        800 => 'oklch(0.29 0.045 170)',
        900 => 'oklch(0.25 0.038 170)',
        950 => 'oklch(0.19 0.028 171)',
    ];

    /**
     * Gray: the logo's Mist (50) to its Obsidian (950), which is the dark
     * canvas, with a little green all the way through. Shade 500 is the
     * lightest that sets text on a light surface, at 5.9 to 1 on white.
     *
     * @var array<int, string>
     */
    private const array MIST_TO_OBSIDIAN = [
        50 => '#f6f7f5',
        100 => '#eef1ee',
        200 => '#e3e7e4',
        300 => '#cdd4d0',
        400 => '#8f9b95',
        500 => '#5c6661',
        600 => '#4a544f',
        700 => '#3b423f',
        800 => '#262d2a',
        900 => '#19201d',
        950 => '#0f1412',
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
     * Warning: Sun, the yellow of the website, for what could use a person's
     * attention. Shade 400 is #F4B740. Shades 600 and up set text.
     *
     * @var array<int, string>
     */
    private const array SUN = [
        50 => '#fef9ec',
        100 => '#fdf2d8',
        200 => '#fae4b0',
        300 => '#f7cf7a',
        400 => '#f4b740',
        500 => '#d4951d',
        600 => '#966007',
        700 => '#7f5000',
        800 => '#643f04',
        900 => '#4d3108',
        950 => '#2c1b03',
    ];

    /**
     * Danger: a warm red, for what failed, was voided, or cannot be undone.
     *
     * @var array<int, string>
     */
    private const array WARM_RED = [
        50 => '#fef3f2',
        100 => '#fee4e2',
        200 => '#fecdca',
        300 => '#fda29b',
        400 => '#f97066',
        500 => '#ec4a3f',
        600 => '#c9291d',
        700 => '#a92318',
        800 => '#8c2018',
        900 => '#73251c',
        950 => '#46100b',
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
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            // Each person's own choice. Whether the organization asks it of
            // everyone is a setting read on each request, by RequireTwoStepSignIn.
            ->multiFactorAuthentication(fn (): array => TwoStepProviders::offered())
            ->userMenuItems([
                'sign-in-security' => fn (): Action => Action::make('signInSecurity')
                    ->label('Sign-in security')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->url(fn (): string => SignInSecurity::getUrl())
                    ->visible(fn (): bool => app(TwoStepSignIn::class)->isOffered()),
            ])
            ->brandName('DonorOS')
            ->brandLogo(fn (): string => asset('brand/donoros-logo.svg'))
            ->darkModeBrandLogo(fn (): string => asset('brand/donoros-logo-dark-bg.svg'))
            ->brandLogoHeight('1.6rem')
            ->favicon(fn (): string => asset('favicon.svg'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.app.icons'))
            ->viteTheme('resources/css/filament/app/theme.css')
            ->colors([
                'primary' => self::DEEP_FOREST,
                'gray' => self::MIST_TO_OBSIDIAN,
                'success' => self::EMERALD,
                'info' => self::FRESH_SAGE,
                'warning' => self::SUN,
                'danger' => self::WARM_RED,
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
                fn (): string => Blade::render('@livewire(\App\Livewire\QuickGift::class)').$this->assistantButton(),
            )
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => $this->hasAssistant()
                ? Blade::render('@livewire(\App\Livewire\Assistant::class)')
                : '')
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->authenticatedRoutes(function (): void {
                Route::middleware('can:'.Ability::ManageGifts->value)->group(function (): void {
                    Route::get('/receipts/{receipt}/pdf', ReceiptPdfController::class)->name('receipts.pdf');
                    Route::get('/receipt-runs/{run}/packet', ReceiptRunPacketController::class)->name('receipt-runs.packet');
                    Route::get('/gift-batches/{batch}/deposit-summary', DepositSummaryController::class)->name('gift-batches.deposit-summary');
                });

                // Each checks the ability of the page it exports.
                Route::get('/reports/{view}/export', ViewExportController::class)->where('view', '[a-z0-9-]+')->name('reports.export');
                Route::get('/data-health/{check}/export', DataHealthExportController::class)->where('check', '[a-z0-9-]+')->name('data-health.export');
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
                RequireTwoStepSignIn::class,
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

    /**
     * Whether the page is drawn for a person who can use the assistant. It
     * is not drawn for anyone else, so that a page without it does no more
     * than it did.
     */
    private function hasAssistant(): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(AssistantService::class)->isAvailableTo($user);
    }

    private function assistantButton(): string
    {
        return $this->hasAssistant() ? view('filament.app.assistant.button')->render() : '';
    }
}
