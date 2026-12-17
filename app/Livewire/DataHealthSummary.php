<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Pages\DataHealth;
use App\Services\DataHealth\Data\DataHealthFinding;
use App\Services\DataHealth\DataHealthService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Data health, on Home: what the checks of the records on file found, each
 * with a way into its list. The checks are counted once Home has been
 * drawn, so the page waits for none of them, and they stay live: a gift
 * recorded from Quick Gift counts them again.
 */
#[Defer]
final class DataHealthSummary extends Component
{
    public function mount(): void
    {
        abort_unless(DataHealth::canAccess(), 403);
    }

    #[On('gift-recorded')]
    public function refreshChecks(): void {}

    public function placeholder(): View
    {
        return view('filament.app.home.data-health-placeholder', ['url' => DataHealth::getUrl()]);
    }

    public function render(DataHealthService $health): View
    {
        return view('filament.app.home.data-health', [
            'dataHealth' => [
                'findings' => array_map(
                    DataHealth::present(...),
                    array_values(array_filter($health->summary(), fn (DataHealthFinding $finding): bool => $finding->count > 0)),
                ),
                'isChecking' => $health->isChecking(),
                'url' => DataHealth::getUrl(),
            ],
        ]);
    }
}
