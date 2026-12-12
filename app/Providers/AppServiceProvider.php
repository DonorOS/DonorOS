<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\User;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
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
