<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Tables\MoneyColumn;
use App\Models\Pledge;
use App\Services\Giving\Data\PledgeBalance;
use App\Services\Giving\PledgeBalanceService;
use App\Services\Money\MoneyService;
use App\Services\Views\OperationalViewService;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Enumerable;

final class OpenPledges extends OperationalView
{
    protected static ?string $title = 'Open Pledges';

    protected static ?string $slug = 'reports/open-pledges';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHandRaised;

    /**
     * The balance of each pledge read so far in this request.
     *
     * @var array<int, PledgeBalance>
     */
    private array $balances = [];

    public static function description(): string
    {
        return 'Pledges that are still being paid, with what has come in against each.';
    }

    public static function records(): Builder
    {
        return app(OperationalViewService::class)->openPledges();
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->defaultSort('pledged_on', 'desc')
            ->recordUrl(fn (Pledge $record): ?string => ConstituentResource::profileUrl($record->constituent_id))
            ->emptyStateHeading('No pledges are open');
    }

    protected function columns(): array
    {
        return [
            TextColumn::make('constituent.display_name')
                ->label('Donor')
                ->weight('medium')
                ->searchable(),
            TextColumn::make('campaign.name')
                ->label('For')
                ->state(fn (Pledge $record): ?string => $record->campaign->name ?? $record->fund?->name)
                ->placeholder('—'),
            MoneyColumn::make('total_cents')
                ->label('Pledged')
                ->sortable(),
            MoneyColumn::make('received')
                ->label('Paid')
                ->state(fn (Pledge $record): int => $this->balance($record)->receivedCents),
            MoneyColumn::make('remaining')
                ->label('Remaining')
                ->state(fn (Pledge $record): int => $this->balance($record)->outstandingCents),
            ViewColumn::make('progress')
                ->label('Progress')
                ->view('filament.app.tables.progress')
                ->state(fn (Pledge $record): int => $this->percentPaid($record)),
            TextColumn::make('pledged_on')
                ->label('Pledged on')
                ->date('M j, Y')
                ->sortable(),
            TextColumn::make('ends_on')
                ->label('Due by')
                ->date('M j, Y')
                ->placeholder('—')
                ->sortable(),
        ];
    }

    protected function exportColumns(): array
    {
        $money = app(MoneyService::class);

        return [
            'Donor' => fn (Model $pledge): ?string => $pledge->getRelationValue('constituent')?->getAttribute('display_name'),
            'Campaign' => fn (Model $pledge): ?string => $pledge->getRelationValue('campaign')?->getAttribute('name'),
            'Fund' => fn (Model $pledge): ?string => $pledge->getRelationValue('fund')?->getAttribute('name'),
            'Pledged' => fn (Model $pledge): string => $money->toDecimal((int) $pledge->getAttribute('total_cents')),
            'Paid' => fn (Model $pledge): ?string => $pledge instanceof Pledge ? $money->toDecimal($this->balance($pledge)->receivedCents) : null,
            'Remaining' => fn (Model $pledge): ?string => $pledge instanceof Pledge ? $money->toDecimal($this->balance($pledge)->outstandingCents) : null,
            'Currency' => fn (Model $pledge): ?string => $pledge->getAttribute('currency'),
            'Pledged on' => fn (Model $pledge): ?string => $pledge->getAttribute('pledged_on')?->toDateString(),
            'Due by' => fn (Model $pledge): ?string => $pledge->getAttribute('ends_on')?->toDateString(),
        ];
    }

    /**
     * A pledge's balance. The first that a page asks for brings the
     * balances of every pledge on the page with it, in one query.
     */
    private function balance(Pledge $pledge): PledgeBalance
    {
        if (! isset($this->balances[$pledge->id])) {
            $records = $this->getTableRecords();
            $page = $records instanceof Enumerable ? $records : collect($records->items());

            $this->balances += app(PledgeBalanceService::class)->forPledges($page->filter(fn (Model $record): bool => $record instanceof Pledge));
        }

        return $this->balances[$pledge->id] ??= app(PledgeBalanceService::class)->for($pledge);
    }

    private function percentPaid(Pledge $pledge): int
    {
        $balance = $this->balance($pledge);

        return app(MoneyService::class)->percentOf($balance->receivedCents, $balance->pledgedCents);
    }
}
