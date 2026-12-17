<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Enums\StewardshipCueType;
use App\Filament\Pages\Reports\ExpiringCards;
use App\Filament\Pages\Reports\FirstTimeDonors;
use App\Filament\Pages\Reports\Lybunt;
use App\Filament\Pages\Reports\RecurringAttention;
use App\Filament\Pages\ViewsAndReports;
use App\Services\Stewardship\Data\StewardshipCue;
use App\Services\Stewardship\StewardshipCuesService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Worth a look, on Home: the stewardship cues that concern someone today,
 * each with the pinned view behind it. They are counted once Home has been
 * drawn, so the page waits for none of them, and they stay live: a gift
 * recorded from Quick Gift counts them again.
 */
#[Defer]
final class StewardshipCues extends Component
{
    public function mount(): void
    {
        abort_unless(ViewsAndReports::canAccess(), 403);
    }

    #[On('gift-recorded')]
    public function refreshCues(): void {}

    public function placeholder(): View
    {
        return view('filament.app.home.worth-a-look-placeholder');
    }

    public function render(StewardshipCuesService $cues): View
    {
        return view('filament.app.home.worth-a-look', [
            'cues' => array_map(fn (StewardshipCue $cue): array => [
                'cue' => $cue,
                'url' => match ($cue->type) {
                    StewardshipCueType::FirstTimeDonors => FirstTimeDonors::getUrl(),
                    StewardshipCueType::LapsedDonors => Lybunt::getUrl(),
                    StewardshipCueType::RecurringAttention => RecurringAttention::getUrl(),
                    StewardshipCueType::ExpiringCards => ExpiringCards::getUrl(),
                },
            ], $cues->waiting()),
        ]);
    }
}
