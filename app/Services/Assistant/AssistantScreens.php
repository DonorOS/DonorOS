<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Enums\AssistantArea;
use App\Services\Assistant\Data\AssistantScreen;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Support\Str;

/**
 * Tells which screen of the workspace an address is, for the assistant
 * (RFC 004, section 2). A screen is named by what it shows, and a record on
 * it by id: no donor's name is read here.
 */
final class AssistantScreens
{
    /**
     * Each page by its route's name, less the panel's prefix: its area, its
     * name, and the kind of record its address holds. A page not listed
     * takes the entry of the nearest one above it.
     *
     * @var array<string, array{AssistantArea, string, 2?: string}>
     */
    private const array PAGES = [
        'pages.home' => [AssistantArea::Overview, 'Home'],
        'resources.people' => [AssistantArea::People, 'People & Households'],
        'resources.people.view' => [AssistantArea::People, 'Donor profile', 'constituent'],
        'resources.gifts' => [AssistantArea::Gifts, 'Gifts'],
        'resources.gifts.view' => [AssistantArea::Gifts, 'Gift', 'gift'],
        'resources.gift-batches' => [AssistantArea::Gifts, 'Gift batches'],
        'resources.gift-batches.enter' => [AssistantArea::Gifts, 'Batch entry', 'gift_batch'],
        'pages.receipts' => [AssistantArea::Gifts, 'Receipts'],
        'campaigns' => [AssistantArea::Campaigns, 'Campaigns & Funds'],
        'pages.reports' => [AssistantArea::Reports, 'Views & Reports'],
        'pages.data-health' => [AssistantArea::DataHealth, 'Data Health'],
        'pages.ai' => [AssistantArea::Overview, 'AI Connections'],
        'pages.settings' => [AssistantArea::Overview, 'Settings'],
        'pages.account' => [AssistantArea::Overview, 'Your sign-in'],
    ];

    private const string PANEL = 'filament.app.';

    public function __construct(
        private readonly ExtensionRegistry $extensions,
    ) {}

    /**
     * @param  mixed  $record  The record's key, as the address holds it.
     * @param  string|null  $page  The class that draws the page.
     */
    public function for(?string $routeName, mixed $record = null, ?string $page = null): AssistantScreen
    {
        $name = Str::after((string) $routeName, self::PANEL);
        $extension = $this->extensionOf($page);
        $at = $name;

        while (! isset(self::PAGES[$at]) && str_contains($at, '.')) {
            $at = Str::beforeLast($at, '.');
        }

        [$area, $title, $recordType] = [...self::PAGES[$at] ?? [
            $extension === null ? AssistantArea::Overview : AssistantArea::Extensions,
            $extension === null ? 'DonorOS' : (string) $this->extensions->find($extension)?->name(),
        ], null, null];

        // A view under Views & Reports is told apart by its own name.
        if ($at !== $name && $area === AssistantArea::Reports) {
            $title .= ': '.Str::headline(Str::afterLast($name, '.'));
        }

        $recordId = $recordType !== null && ctype_digit((string) (is_scalar($record) ? $record : '')) ? (int) $record : null;

        return new AssistantScreen($area, $title, $recordId === null ? null : $recordType, $recordId, $extension);
    }

    /**
     * The extension a page belongs to, by the namespace it shares with the
     * extension's own class.
     */
    private function extensionOf(?string $page): ?string
    {
        if ($page === null || str_starts_with($page, 'App\\') || str_starts_with($page, 'Filament\\')) {
            return null;
        }

        foreach ($this->extensions->enabled() as $extension) {
            if (str_starts_with($page, Str::beforeLast($extension::class, '\\').'\\')) {
                return $extension->slug();
            }
        }

        return null;
    }
}
