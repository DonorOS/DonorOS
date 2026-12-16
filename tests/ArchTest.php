<?php

declare(strict_types=1);

use App\Contracts\Events\DomainEvent;
use Illuminate\Database\Eloquent\SoftDeletes;

arch()->preset()->php();

arch()->preset()->security();

// Filament names its panel providers "*PanelProvider" instead of "*ServiceProvider".
// ExtensionServiceProvider is the one provider meant to be used: an extension's
// provider extends it.
arch()->preset()->laravel()->ignoring(['App\Providers\Filament', 'App\Providers\ExtensionServiceProvider']);

arch('code declares strict types')
    ->expect(['App', 'Database', 'Tests'])
    ->toUseStrictTypes();

arch('debugging calls are not left in the code')
    ->expect(['dd', 'ddd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();

arch('enums are string-backed')
    ->expect('App\Enums')
    ->toBeStringBackedEnums();

arch('models are archived, not soft deleted')
    ->expect('App\Models')
    ->not->toUseTrait(SoftDeletes::class);

arch('actions and services are final')
    ->expect(['App\Actions', 'App\Services'])
    ->classes()
    ->toBeFinal();

arch('domain events are immutable and carry no behavior of their own')
    ->expect('App\Events')
    ->classes()
    ->toBeFinal()
    ->toBeReadonly()
    ->toImplement(DomainEvent::class)
    ->not->toUse(['App\Actions', 'App\Services', 'Filament', 'Livewire']);

arch('actions and services do not depend on the interface')
    ->expect(['App\Actions', 'App\Services'])
    ->not->toUse(['Filament', 'Livewire']);

arch('only the Stripe driver uses Stripe\'s library')
    ->expect('Stripe')
    ->toOnlyBeUsedIn('App\Services\Payments\StripePaymentGateway');
