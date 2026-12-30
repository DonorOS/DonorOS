<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds\Resources\Funds;

use App\Actions\Archiving\ArchiveRecordAction;
use App\Enums\Ability;
use App\Enums\FundRestriction;
use App\Filament\Clusters\CampaignsAndFunds\CampaignsAndFundsCluster;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\Pages\ManageFunds;
use App\Filament\Tables\MoneyColumn;
use App\Models\Fund;
use App\Services\Organization\OrganizationSettingsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Funds: where a gift goes in the accounting system. A fund that gifts
 * point to is never deleted. It is archived.
 */
final class FundResource extends Resource
{
    protected static ?string $model = Fund::class;

    protected static ?string $cluster = CampaignsAndFundsCluster::class;

    protected static ?string $slug = 'funds';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 2;

    protected static ?int $globalSearchSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->columnSpanFull(),
                TextInput::make('code')
                    ->maxLength(32)
                    ->unique(ignoreRecord: true)
                    ->extraInputAttributes(['class' => 'font-mono']),
                TextInput::make('gl_code')
                    ->label('GL code')
                    ->maxLength(64)
                    ->extraInputAttributes(['class' => 'font-mono']),
                ToggleButtons::make('restriction')
                    ->options(FundRestriction::class)
                    ->default(FundRestriction::Unrestricted)
                    ->inline()
                    ->required()
                    ->columnSpanFull(),
                Textarea::make('description')
                    ->rows(2)
                    ->maxLength(2000)
                    ->columnSpanFull(),
                Toggle::make('is_public')
                    ->label('Offer on giving pages')
                    ->helperText('Donors may choose this fund on a giving page that is not tied to one fund.')
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->weight('medium')
                    ->description(fn (Fund $record): ?string => $record->description)
                    ->searchable(['name', 'code', 'gl_code'])
                    ->sortable()
                    ->wrap(),
                TextColumn::make('gl_code')
                    ->label('GL code')
                    ->fontFamily(FontFamily::Mono)
                    ->placeholder('—'),
                TextColumn::make('restriction')
                    ->badge(),
                TextColumn::make('archived_at')
                    ->label('Status')
                    ->state(fn (Fund $record): string => $record->isArchived() ? 'Archived' : 'Active')
                    ->badge()
                    ->color(fn (Fund $record): string => $record->isArchived() ? 'gray' : 'success'),
                MoneyColumn::make('year_to_date')
                    ->label(fn (): string => app(OrganizationSettingsService::class)->fiscalYearLabel().' raised')
                    ->state(fn (Fund $record, ManageFunds $livewire): ?int => $livewire->raisedThisYear($record))
                    ->placeholder('Adding up…'),
                MoneyColumn::make('lifetime')
                    ->label('Lifetime raised')
                    ->state(fn (Fund $record, ManageFunds $livewire): ?int => $livewire->raisedLifetime($record))
                    ->placeholder('Adding up…'),
            ])
            ->filters([
                SelectFilter::make('restriction')
                    ->options(FundRestriction::class),
                TernaryFilter::make('archived')
                    ->label('Status')
                    ->placeholder('Active')
                    ->trueLabel('Archived')
                    ->falseLabel('All')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('archived_at'),
                        false: fn (Builder $query): Builder => $query,
                        blank: fn (Builder $query): Builder => $query->whereNull('archived_at'),
                    ),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(fn (Fund $record, array $data, EditAction $action, ManageFunds $livewire): Fund => $livewire->save($action, $data, $record)),
                Action::make('archive')
                    ->authorize(Ability::ManageCampaignsAndFunds)
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('gray')
                    ->visible(fn (Fund $record): bool => ! $record->isArchived())
                    ->requiresConfirmation()
                    ->modalDescription('The fund keeps its history and is no longer offered for new gifts.')
                    ->action(fn (Fund $record, ArchiveRecordAction $archive) => $archive->archive($record)),
                Action::make('restore')
                    ->authorize(Ability::ManageCampaignsAndFunds)
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (Fund $record): bool => $record->isArchived())
                    ->action(fn (Fund $record, ArchiveRecordAction $archive) => $archive->restore($record)),
            ])
            ->defaultSort('name')
            ->emptyStateHeading('No funds yet');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageFunds::route('/'),
        ];
    }

    /**
     * @return list<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'code', 'gl_code'];
    }

    public static function getGlobalSearchResultUrl(Model $record): string
    {
        return self::getUrl('index', ['search' => $record->getAttribute('name'), 'filters' => ['archived' => ['value' => '0']]]);
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Fund) {
            return [];
        }

        return array_filter([
            'Fund' => $record->restriction->getLabel(),
            'GL code' => $record->gl_code,
        ]);
    }
}
