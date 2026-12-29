<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts;

use DonorOS\MatchingGifts\Filament\Pages\MatchingGifts;
use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * What the extension adds to the panel: its view under Views & Reports.
 */
final class MatchingGiftsPlugin implements Plugin
{
    public function getId(): string
    {
        return 'ext_matching_gifts';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            MatchingGifts::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
