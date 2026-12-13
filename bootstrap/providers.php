<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\DemoModeServiceProvider;
use App\Providers\Filament\AppPanelProvider;

return [
    AppServiceProvider::class,
    DemoModeServiceProvider::class,
    AppPanelProvider::class,
];
