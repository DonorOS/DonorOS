<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Livewire;

use DonorOS\MatchingGifts\Filament\Concerns\ManagesMatches;
use DonorOS\MatchingGifts\Services\MatchService;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The section Matching Gifts adds to a gift's page: the matches expected
 * of that gift, and what became of each.
 */
final class GiftMatches extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;
    use ManagesMatches;

    #[Locked]
    public int $giftId;

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(MatchService::class)->listed()->where('gift_id', $this->giftId))
            ->columns($this->matchColumns(withGift: false))
            ->recordActions(array_values($this->matchActions()))
            ->defaultSort('id')
            ->paginated(false)
            ->emptyStateHeading('No employer match is expected')
            ->emptyStateDescription('If the donor\'s employer matches gifts, choose "Expect an employer match" under More.');
    }

    /**
     * Drawn again when the page above notes a new match.
     */
    #[On('matching-gifts-changed')]
    public function matchesChanged(): void
    {
        $this->resetTable();
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->table }}

                <x-filament-actions::modals />
            </div>
            BLADE;
    }
}
