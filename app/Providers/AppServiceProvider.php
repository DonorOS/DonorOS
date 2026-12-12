<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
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
        ]);
    }
}
