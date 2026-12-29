<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\Ability;
use App\Filament\Extensions\ExtensionParts;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\Household;
use App\Models\Interaction;
use App\Models\User;
use App\Notifications\PasswordResetNotification;
use App\Services\Extensions\ExtensionAbilities;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\StripePaymentGateway;
use Filament\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The route parameters that name a record by its id.
     *
     * @var list<string>
     */
    private const array RECORD_KEYS = ['record', 'batch', 'receipt', 'run', 'user', 'export', 'import', 'migration'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // An address names a record by its id, and PostgreSQL refuses to
        // compare an id with anything but a whole number in range. Any other
        // key is answered as a missing page before it reaches a query. The
        // patterns are set here, not in boot(), so that they are in place
        // before a package draws its routes.
        Route::patterns(array_fill_keys(self::RECORD_KEYS, '[0-9]{1,18}'));

        // Read once and shared for the length of a request.
        $this->app->scoped(OrganizationSettingsService::class);
        $this->app->scoped(MoneyService::class);

        // Built from the environment each time it is asked for, so it is
        // never holding a key that has since changed.
        $this->app->bind(StripePaymentGateway::class, fn (): StripePaymentGateway => new StripePaymentGateway(
            config('services.stripe.secret'),
            config('services.stripe.webhook_secret'),
            (int) config('services.stripe.fee_basis_points', 290),
            (int) config('services.stripe.fee_fixed_cents', 30),
        ));
        // Stripe is registered as any other gateway is: by name, with the
        // manager. An extension adds its own driver the same way.
        $this->callAfterResolving(PaymentGatewayManager::class, function (PaymentGatewayManager $gateways): void {
            $gateways->extend(
                StripePaymentGateway::PROVIDER,
                fn (Container $app): PaymentGateway => $app->make(StripePaymentGateway::class),
            );
        });
        $this->app->bind(PaymentGateway::class, fn (Application $app): PaymentGateway => $app->make(PaymentGatewayManager::class)->default());

        // The panel's password reset sends this message in place of its own.
        $this->app->bind(ResetPassword::class, PasswordResetNotification::class);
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
            'gift_batch' => GiftBatch::class,
            'interaction' => Interaction::class,
            'fund' => Fund::class,
            'campaign' => Campaign::class,
            'user' => User::class,
        ]);

        // A relation read in a loop without being loaded runs a query for
        // every row. In development and in the tests that is an error, so
        // it is found before it reaches a list of thousands. In production
        // the query still runs, as it always has.
        Model::preventLazyLoading($this->app->environment('local', 'testing'));

        // Each ability is a gate, answered by the user's role. Policies and
        // Filament actions ask for them by name.
        foreach (Ability::cases() as $ability) {
            Gate::define($ability->value, fn (User $user): bool => $user->allows($ability));
        }

        // An ability an extension declares is answered by the extension's
        // own list of roles, and by nothing else. Nobody holds one while
        // its extension is turned off.
        Gate::before(function (User $user, string $ability): ?bool {
            $abilities = $this->app->make(ExtensionAbilities::class);

            return $abilities->names($ability) ? $abilities->allows($user, $ability) : null;
        });

        // A password is the only thing between a guess and the donor file,
        // so it is held to a length that guessing does not reach.
        Password::defaults(fn (): Password => Password::min(12));

        // A widget or a profile section an extension adds is drawn so that
        // one that throws leaves the rest of its page standing.
        $this->app->make(ExtensionParts::class)->listen();

        // The pages anyone can reach without signing in: opening one, and
        // submitting its form.
        RateLimiter::for('public-pages', fn (Request $request): Limit => Limit::perMinute(120)->by((string) $request->ip()));
        RateLimiter::for('public-forms', fn (Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));
    }
}
