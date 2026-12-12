<?php

declare(strict_types=1);

arch()->preset()->php();

arch()->preset()->security();

// Filament names its panel providers "*PanelProvider" instead of "*ServiceProvider".
arch()->preset()->laravel()->ignoring('App\Providers\Filament');

arch('code declares strict types')
    ->expect(['App', 'Database', 'Tests'])
    ->toUseStrictTypes();

arch('debugging calls are not left in the code')
    ->expect(['dd', 'ddd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();
