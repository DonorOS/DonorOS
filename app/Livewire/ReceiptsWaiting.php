<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Pages\Receipts;
use App\Services\Receipts\ReceiptRunService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * What is waiting for a receipt, on the Receipts tab: the gifts no receipt
 * lists, or the posted batches that hold some of them. Each is counted over
 * the whole ledger, so it is counted once the page has been drawn, in a
 * request of its own, and again when a run starts or ends. The page is drawn
 * again every few seconds while a run is under way, and must not count the
 * ledger each time it is.
 */
#[Defer]
final class ReceiptsWaiting extends Component
{
    public const string GIFTS = 'gifts';

    public const string BATCHES = 'batches';

    /**
     * The event the Receipts tab raises when what is waiting may have changed.
     */
    public const string COUNT_AGAIN = 'receipts-waiting-changed';

    #[Locked]
    public string $what = self::GIFTS;

    public function mount(string $what): void
    {
        abort_unless(in_array($what, [self::GIFTS, self::BATCHES], true) && Receipts::canAccess(), 403);

        $this->what = $what;
    }

    #[On(self::COUNT_AGAIN)]
    #[On('gift-recorded')]
    public function countAgain(): void {}

    public function placeholder(): View
    {
        return view('filament.app.receipts.waiting-placeholder');
    }

    public function render(ReceiptRunService $runs): View
    {
        return view('filament.app.receipts.waiting', [
            'what' => $this->what,
            'count' => $this->what === self::GIFTS ? $runs->unacknowledgedCount() : count($runs->batchesAwaitingReceipts()),
        ]);
    }
}
