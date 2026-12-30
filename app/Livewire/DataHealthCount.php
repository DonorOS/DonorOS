<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Pages\DataHealth;
use App\Services\DataHealth\Checks\LikelyDuplicatesCheck;
use App\Services\DataHealth\DataHealthService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * What one check of the records on file found, on the Data Health page. A
 * check counts over every record, so each is counted once the page has been
 * drawn, in a request of its own: the page waits for none, and a quick check
 * is not held up by a slow one. While the records are still being compared,
 * the count of duplicates is taken again every so often.
 */
#[Defer]
final class DataHealthCount extends Component
{
    #[Locked]
    public string $check = '';

    public function mount(string $check, DataHealthService $health): void
    {
        abort_unless(DataHealth::canAccess() && $health->find($check) !== null, 403);

        $this->check = $check;
    }

    public function placeholder(): View
    {
        return view('filament.app.data-health.count-placeholder');
    }

    public function render(DataHealthService $health): View
    {
        $count = $health->find($this->check)?->count() ?? 0;

        return view('filament.app.data-health.count', [
            'count' => $count,
            'unit' => DataHealth::unit($this->check, $count),
            'mayRise' => $this->check === LikelyDuplicatesCheck::KEY && $health->isChecking(),
        ]);
    }
}
