<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Pages\Home;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\User;
use App\Services\Dashboard\HomeDashboardService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Defer;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Home's key figures: the year's revenue against the goal, retention,
 * sustainers, and gifts to acknowledge. Retention compares two years of
 * giving and the last counts over the whole ledger, so the figures are
 * worked out once Home has been drawn and the page waits for none of them.
 * They stay live: a gift recorded from Quick Gift works them out again.
 */
#[Defer]
final class HomeFigures extends Component
{
    /**
     * Every role sees Home, so anyone who is signed in sees its figures.
     */
    public function mount(): void
    {
        abort_unless(Auth::user() instanceof User && Home::canAccess(), 403);
    }

    #[On('gift-recorded')]
    public function refreshFigures(): void {}

    public function placeholder(): View
    {
        $year = app(OrganizationSettingsService::class)->fiscalYearLabel();

        return view('filament.app.home.figures-placeholder', [
            'headings' => ["{$year} revenue", 'Donor retention', 'Monthly sustainers', 'Unacknowledged gifts'],
        ]);
    }

    public function render(HomeDashboardService $dashboard, MoneyService $money): View
    {
        return view('filament.app.home.figures', [
            'kpis' => $dashboard->kpis(),
            'money' => $money,
            'unacknowledgedUrl' => GiftResource::canAccess()
                ? GiftResource::getUrl('index', ['filters' => ['acknowledgment' => ['value' => 'unacknowledged']]])
                : null,
        ]);
    }
}
