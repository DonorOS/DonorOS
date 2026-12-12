<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Payments\PaymentGateway;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\User;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\StripePaymentGateway;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Read once and shared for the length of a request.
        $this->app->scoped(OrganizationSettingsService::class);
        $this->app->scoped(MoneyService::class);

        // Built from the environment each time it is asked for, so it is
        // never holding a key that has since changed.
        $this->app->bind(StripePaymentGateway::class, fn (): StripePaymentGateway => new StripePaymentGateway(
            config('services.stripe.secret'),
            config('services.stripe.webhook_secret'),
        ));
        $this->app->bind(PaymentGateway::class, fn (Application $app): PaymentGateway => $app->make(PaymentGatewayManager::class)->default());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Polymorphic rows store these aliases, not class names, so a model
        // can be renamed without rewriting data.
        Relation::enforceMorphMap([
            'constituent' => Constituent::class,
            'household' => Household::class,
            'gift' => Gift::class,
            'user' => User::class,
        ]);
    }
}
