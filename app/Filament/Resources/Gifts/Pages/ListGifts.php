<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gifts\Pages;

use App\Filament\Concerns\HasGiftsSubNavigation;
use App\Filament\Resources\Gifts\GiftResource;
use Filament\Resources\Pages\ListRecords;
use Livewire\Attributes\On;

final class ListGifts extends ListRecords
{
    use HasGiftsSubNavigation;

    protected static string $resource = GiftResource::class;

    /**
     * Show a gift recorded from Quick Gift without a reload.
     */
    #[On('gift-recorded')]
    public function refreshLedger(): void
    {
        $this->resetTable();
    }
}
