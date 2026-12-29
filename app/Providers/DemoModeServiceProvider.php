<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Extensions\PublicDemo;
use App\Contracts\Payments\PaymentGateway;
use App\Filament\Auth\Login;
use App\Livewire\DemoSignIn;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\Drivers\AssistantDriver;
use App\Services\Assistant\Drivers\DemoDriver;
use App\Services\Demo\DemoActivityLog;
use App\Services\Demo\DemoMode;
use App\Services\Payments\DemoPaymentGateway;
use App\Services\Payments\PaymentGatewayManager;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Login as SignedIn;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Makes an installation a public demo while `DONOROS_DEMO_MODE` is on:
 * sample data anyone may sign in to, which sends nothing out.
 *
 * Everything demo mode adds is added here, and only while it is on: the
 * demo gateway, the mailer that sends nothing, the notice in the top bar,
 * the one-click sign-in, and the activity log of what visitors do. What it refuses is refused by the actions,
 * which ask `DemoMode`. Off, this provider adds nothing: it only answers
 * an extension that asks whether this is a demo.
 */
final class DemoModeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // An extension asks through the contract, on or off.
        $this->app->bind(PublicDemo::class, DemoMode::class);

        if (! $this->isEnabled()) {
            return;
        }

        // Whatever the environment says, no message leaves a demo and no
        // payment or AI provider is reached. App\Listeners\HoldDemoMail stops a
        // message before it reaches this mailer, which would only discard it.
        config([
            'mail.default' => 'array',
            'donoros.payments.gateway' => DemoPaymentGateway::PROVIDER,
            'donoros.assistant.provider' => DemoDriver::PROVIDER,
        ]);

        // The assistant answers from the sample data, and asks no AI.
        $this->callAfterResolving(AssistantDrivers::class, function (AssistantDrivers $drivers): void {
            $drivers->extend(DemoDriver::PROVIDER, fn (): AssistantDriver => new DemoDriver);
        });

        $this->callAfterResolving(PaymentGatewayManager::class, function (PaymentGatewayManager $gateways): void {
            $gateways->extend(
                DemoPaymentGateway::PROVIDER,
                fn (Container $app): PaymentGateway => $app->make(DemoPaymentGateway::class),
            );
        });
    }

    public function boot(): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $this->loadRoutesFrom(base_path('routes/demo.php'));

        FilamentView::registerRenderHook(
            PanelsRenderHook::TOPBAR_BEFORE,
            fn (): View => view('filament.app.demo.banner', ['hours' => DemoMode::RESET_EVERY_HOURS]),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE,
            fn (): string => Blade::render('@livewire(\''.DemoSignIn::class.'\')'),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::SIMPLE_LAYOUT_END,
            fn (): View => view('filament.app.demo.about'),
            scopes: Login::class,
        );

        // For the demo's operator: sign-ins, page views, and actions, with
        // nothing of who the visitor is or what they typed.
        Event::listen(SignedIn::class, [DemoActivityLog::class, 'signedIn']);
        Event::listen(RequestHandled::class, [DemoActivityLog::class, 'requestHandled']);
    }

    private function isEnabled(): bool
    {
        return $this->app->make(DemoMode::class)->isEnabled();
    }
}
