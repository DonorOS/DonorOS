<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\DemoModeServiceProvider;
use App\Providers\Filament\AppPanelProvider;
use App\Providers\McpServiceProvider;

return [
    AppServiceProvider::class,
    DemoModeServiceProvider::class,
    McpServiceProvider::class,
    AppPanelProvider::class,
];
