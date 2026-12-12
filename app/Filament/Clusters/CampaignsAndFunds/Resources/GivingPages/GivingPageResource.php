<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds\Resources\GivingPages;

use App\Filament\Clusters\CampaignsAndFunds\CampaignsAndFundsCluster;
use App\Filament\Clusters\CampaignsAndFunds\Resources\GivingPages\Pages\ManageGivingPages;
use App\Filament\Forms\MoneyInput;
use App\Filament\Tables\MoneyColumn;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\GivingPage;
use BackedEnum;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The public giving pages, kept beside the campaigns and funds they raise
 * money for.
 */
final class GivingPageResource extends Resource
{
    protected static ?string $model = GivingPage::class;

    protected static ?string $cluster = CampaignsAndFundsCluster::class;

    protected static ?string $slug = 'giving-pages';

    protected static ?string $navigationLabel = 'Giving Pages';

    protected static ?string $modelLabel = 'giving page';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('title')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                        if (blank($get('slug'))) {
                            $set('slug', Str::limit(Str::slug((string) $state), 80, ''));
                        }
                    })
                    ->columnSpanFull(),
                TextInput::make('slug')
                    ->label('Address')
                    ->prefix('/give/')
                    ->helperText('Lower-case letters, digits, and hyphens, such as spring-appeal.')
                    ->required()
                    ->maxLength(80)
                    ->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')
                    ->unique(ignoreRecord: true)
                    ->extraInputAttributes(['class' => 'font-mono'])
                    ->columnSpanFull(),
                Textarea::make('intro')
                    ->label('Introduction')
                    ->helperText('A few sentences shown above the form.')
                    ->rows(3)
                    ->maxLength(2000)
                    ->columnSpanFull(),
                Select::make('fund_id')
                    ->label('Fund')
                    ->placeholder('The donor chooses')
                    ->helperText('Leave empty to offer the funds marked for giving pages.')
                    ->options(fn (): array => Fund::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => Fund::query()->whereKey($value)->value('name'))
                    ->searchable()
                    ->preload(),
                Select::make('campaign_id')
                    ->label('Campaign')
                    ->placeholder('No campaign')
                    ->options(fn (): array => Campaign::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => Campaign::query()->whereKey($value)->value('name'))
                    ->searchable()
                    ->preload(),
                Repeater::make('preset_amounts')
                    ->label('Suggested amounts')
                    ->simple(MoneyInput::make('amount')->required())
                    ->default(GivingPage::STANDARD_AMOUNTS)
                    ->minItems(1)
                    ->maxItems(6)
                    ->reorderable(false)
                    ->addActionLabel('Add an amount')
                    ->grid(3)
                    ->columnSpanFull(),
                Toggle::make('allow_recurring')
                    ->label('Offer monthly giving')
                    ->default(true),
                Toggle::make('allow_fee_coverage')
                    ->label('Let donors cover the processing fee')
                    ->default(true),
                Toggle::make('is_published')
                    ->label('Published')
                    ->helperText('Anyone with the address can open a published page.')
                    ->live(),
                Toggle::make('is_default')
                    ->label('Also show this page at /give')
                    ->helperText('One page at a time. Turning this on takes it from the page that had it.')
                    ->disabled(fn (Get $get): bool => ! $get('is_published'))
                    ->dehydrated(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['fund', 'campaign']))
            ->columns([
                TextColumn::make('title')
                    ->weight('medium')
                    ->description(fn (GivingPage $record): string => "/give/{$record->slug}".($record->is_default ? ' · also at /give' : ''))
                    ->searchable(['title', 'slug'])
                    ->sortable()
                    ->wrap(),
                TextColumn::make('fund.name')
                    ->label('Fund')
                    ->placeholder('The donor chooses'),
                TextColumn::make('campaign.name')
                    ->label('Campaign')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('status')
                    ->state(fn (GivingPage $record): string => match (true) {
                        $record->isArchived() => 'Archived',
                        $record->is_published => 'Published',
                        default => 'Draft',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Published' => 'success',
                        'Draft' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('gifts')
                    ->label('Gifts')
                    ->state(fn (GivingPage $record, ManageGivingPages $livewire): int => $livewire->giftCount($record))
                    ->numeric()
                    ->fontFamily(FontFamily::Sans)
                    ->alignEnd(),
                MoneyColumn::make('raised')
                    ->label('Raised')
                    ->state(fn (GivingPage $record, ManageGivingPages $livewire): int => $livewire->raised($record)),
            ])
            ->filters([
                TernaryFilter::make('archived')
                    ->label('Status')
                    ->placeholder('In use')
                    ->trueLabel('Archived')
                    ->falseLabel('All')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('archived_at'),
                        false: fn (Builder $query): Builder => $query,
                        blank: fn (Builder $query): Builder => $query->whereNull('archived_at'),
                    ),
            ])
            ->defaultSort('title')
            ->emptyStateHeading('No giving pages yet')
            ->emptyStateDescription('A giving page is a public form where donors give online.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageGivingPages::route('/'),
        ];
    }
}
