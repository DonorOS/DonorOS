<?php

declare(strict_types=1);

use App\Enums\AssistantArea;
use App\Services\Assistant\AssistantScreens;
use DonorOS\Webhooks\Filament\Pages\WebhookEndpoints;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;

/*
 * Which screen a page is, for the assistant.
 */

it('tells a page by the name of its route', function (string $route, ?string $record, AssistantArea $area, string $title, ?string $recordType): void {
    $screen = app(AssistantScreens::class)->for("filament.app.{$route}", $record);

    expect($screen)
        ->area->toBe($area)
        ->title->toBe($title)
        ->recordType->toBe($recordType)
        ->recordId->toBe($recordType === null ? null : (int) $record);
})->with([
    ['pages.home', null, AssistantArea::Overview, 'Home', null],
    ['resources.people.index', null, AssistantArea::People, 'People & Households', null],
    ['resources.people.view', '12', AssistantArea::People, 'Donor profile', 'constituent'],
    ['resources.people.view', 'twelve', AssistantArea::People, 'Donor profile', null],
    ['resources.gifts.view', '7', AssistantArea::Gifts, 'Gift', 'gift'],
    ['resources.gift-batches.enter', '3', AssistantArea::Gifts, 'Batch entry', 'gift_batch'],
    ['pages.receipts', null, AssistantArea::Gifts, 'Receipts', null],
    ['campaigns.resources.funds.index', null, AssistantArea::Campaigns, 'Campaigns & Funds', null],
    ['pages.reports.lybunt', null, AssistantArea::Reports, 'Views & Reports: Lybunt', null],
    ['pages.data-health', null, AssistantArea::DataHealth, 'Data Health', null],
    ['pages.settings.team', null, AssistantArea::Overview, 'Settings', null],
    ['pages.nothing-we-know', null, AssistantArea::Overview, 'DonorOS', null],
]);

it('knows every page of the workspace', function (): void {
    $unknown = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route): bool => preg_match('/^filament\.app\.(pages|resources|campaigns)\./', (string) $route->getName()) === 1)
        ->filter(fn (RegisteredRoute $route): bool => in_array('GET', $route->methods(), true))
        ->map(fn (RegisteredRoute $route) => [$route->getName(), app(AssistantScreens::class)->for($route->getName(), null, $route->getControllerClass())])
        ->filter(fn (array $page): bool => $page[1]->title === 'DonorOS')
        ->map(fn (array $page): string => $page[0]);

    expect($unknown->values()->all())->toBe([]);
});

it('knows a page of an extension by the extension', function (): void {
    $screen = app(AssistantScreens::class)->for('filament.app.pages.settings.extensions.webhooks', null, WebhookEndpoints::class);

    expect($screen->extension)->toBe('webhooks');
});
