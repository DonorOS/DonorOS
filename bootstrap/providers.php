<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\DemoModeServiceProvider;
use App\Providers\ExtensionDiscoveryServiceProvider;
use App\Providers\Filament\AppPanelProvider;
use App\Providers\McpServiceProvider;

return [
    ExtensionDiscoveryServiceProvider::class,
    AppServiceProvider::class,
    DemoModeServiceProvider::class,
    McpServiceProvider::class,
    AppPanelProvider::class,
];
