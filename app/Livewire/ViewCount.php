<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Pages\Reports\OperationalView;
use App\Filament\Pages\ViewsAndReports;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * How many records a pinned view holds, on its card under Views & Reports
 * and above the view's own table.
 * It is counted once the page has been drawn, each count in a request of
 * its own, so the page waits for none of them and they arrive side by
 * side.
 */
#[Defer]
final class ViewCount extends Component
{
    /**
     * @var class-string<OperationalView>
     */
    #[Locked]
    public string $view;

    public int $count = 0;

    /**
     * Whether the count stands in a line of text, as it does above the
     * view's own table, and not as the figure on a card.
     */
    #[Locked]
    public bool $inLine = false;

    /**
     * @param  class-string<OperationalView>  $view
     */
    public function mount(string $view, bool $inLine = false): void
    {
        abort_unless(in_array($view, ViewsAndReports::VIEWS, true) && $view::canAccess(), 403);

        $this->view = $view;
        $this->inLine = $inLine;
        $this->count = $view::count();
    }

    /**
     * @param  array<string, mixed>  $params  What the component was given: `inLine` chooses the size.
     */
    public function placeholder(array $params = []): string
    {
        return ($params['inLine'] ?? false)
            ? <<<'HTML'
                <span class="inline-block h-4 w-10 animate-pulse rounded bg-gray-950/5 align-middle dark:bg-white/10" role="status" aria-label="Counting"></span>
                HTML
            : <<<'HTML'
                <span class="inline-block h-7 w-12 animate-pulse rounded-md bg-gray-950/5 dark:bg-white/10" role="status" aria-label="Counting"></span>
                HTML;
    }

    public function render(): View
    {
        return view('livewire.view-count');
    }
}
