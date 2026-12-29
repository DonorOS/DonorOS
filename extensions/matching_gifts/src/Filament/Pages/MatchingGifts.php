<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Filament\Pages;

use App\Filament\Concerns\BelongsToViewsAndReports;
use App\Filament\Concerns\RequiresExtensionAbility;
use App\Services\Money\MoneyService;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Filament\Concerns\ManagesMatches;
use DonorOS\MatchingGifts\MatchingGiftsExtension;
use DonorOS\MatchingGifts\Services\MatchService;
use Filament\Actions\ActionGroup;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every employer match, reached from its card on Views & Reports: what is
 * awaited first, then what arrived or will not come.
 */
final class MatchingGifts extends Page implements HasTable
{
    use BelongsToViewsAndReports;
    use InteractsWithTable;
    use ManagesMatches;
    use RequiresExtensionAbility;

    protected static ?string $title = 'Matching Gifts';

    protected static ?string $slug = 'reports/matching-gifts';

    protected string $view = 'donoros-matching-gifts::matches';

    protected static function extensionAbility(): string
    {
        return MatchingGiftsExtension::TRACK;
    }

    /**
     * What is still awaited, in each currency on its own.
     */
    public function getSubheading(): string
    {
        $awaited = app(MatchService::class)->awaited();

        if ($awaited['count'] === 0) {
            return 'No employer match is awaited.';
        }

        $money = app(MoneyService::class);
        $totals = [];

        foreach ($awaited['totals'] as $currency => $cents) {
            $totals[] = $money->format($cents, $currency);
        }

        return ($awaited['count'] === 1 ? '1 match is awaited: ' : "{$awaited['count']} matches are awaited: ").implode(' and ', $totals).'.';
    }

    public function table(Table $table): Table
    {
        $actions = $this->matchActions();

        return $table
            ->query(fn (): Builder => app(MatchService::class)->listed())
            ->columns($this->matchColumns(withGift: true))
            ->filters([
                SelectFilter::make('status')->options(MatchStatus::class),
            ])
            // The step that ends the wait stays in view. The other two share a menu, so that a row fits its page.
            ->recordActions([
                $actions['received'],
                ActionGroup::make([$actions['submitted'], $actions['notComing']]),
            ])
            // What is awaited first, the oldest at the top.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw('case status when ? then 0 when ? then 1 else 2 end', [MatchStatus::Expected->value, MatchStatus::Submitted->value])
                ->orderBy('id'))
            ->paginated([25, 50, 100])
            ->emptyStateHeading('No employer matches yet')
            ->emptyStateDescription('Open a gift whose donor works for an employer that matches gifts, and choose "Expect an employer match" under More.');
    }
}
