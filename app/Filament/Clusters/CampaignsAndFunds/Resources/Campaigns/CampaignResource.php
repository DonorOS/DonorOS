<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns;

use App\Actions\Archiving\ArchiveRecordAction;
use App\Enums\Ability;
use App\Filament\Clusters\CampaignsAndFunds\CampaignsAndFundsCluster;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\Pages\ManageCampaigns;
use App\Filament\Forms\MoneyInput;
use App\Filament\Tables\MoneyColumn;
use App\Models\Campaign;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Campaigns: the appeals and events that gifts are raised through. What a
 * campaign raised is the gift designations credited to it and to the
 * campaigns beneath it.
 */
final class CampaignResource extends Resource
{
    protected static ?string $model = Campaign::class;

    protected static ?string $cluster = CampaignsAndFundsCluster::class;

    protected static ?string $slug = 'all';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 1;

    protected static ?int $globalSearchSort = 5;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                TextInput::make('code')
                    ->maxLength(32)
                    ->unique(ignoreRecord: true)
                    ->extraInputAttributes(['class' => 'font-mono']),
                MoneyInput::make('goal_cents')
                    ->label('Goal'),
                DatePicker::make('starts_on')
                    ->label('Starts'),
                DatePicker::make('ends_on')
                    ->label('Ends')
                    ->afterOrEqual('starts_on'),
                Select::make('parent_id')
                    ->label('Part of')
                    ->options(fn (?Campaign $record): array => Campaign::query()
                        ->active()
                        ->when($record, fn (Builder $query, Campaign $record) => $query->whereKeyNot($record->id))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->columnSpanFull(),
                Textarea::make('description')
                    ->rows(2)
                    ->maxLength(2000)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('parent'))
            ->columns([
                TextColumn::make('name')
                    ->weight('medium')
                    ->description(fn (Campaign $record): ?string => $record->parent === null ? $record->description : "Part of {$record->parent->name}")
                    ->searchable(['name', 'code'])
                    ->sortable()
                    ->wrap(),
                TextColumn::make('starts_on')
                    ->label('Dates')
                    ->state(fn (Campaign $record): ?string => self::dates($record))
                    ->placeholder('Ongoing')
                    ->sortable(),
                MoneyColumn::make('raised')
                    ->label('Raised')
                    ->state(fn (Campaign $record, ManageCampaigns $livewire): ?int => $livewire->raised($record))
                    ->placeholder('Adding up…'),
                MoneyColumn::make('goal_cents')
                    ->label('Goal')
                    ->placeholder('—')
                    ->sortable(),
                ViewColumn::make('progress')
                    ->label('Progress')
                    ->view('filament.app.tables.progress')
                    ->state(fn (Campaign $record, ManageCampaigns $livewire): ?int => $livewire->percentOfGoal($record)),
                TextColumn::make('archived_at')
                    ->label('Status')
                    ->state(fn (Campaign $record): string => $record->isArchived() ? 'Archived' : 'Active')
                    ->badge()
                    ->color(fn (Campaign $record): string => $record->isArchived() ? 'gray' : 'success'),
            ])
            ->filters([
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
                    ->using(fn (Campaign $record, array $data, EditAction $action, ManageCampaigns $livewire): Campaign => $livewire->save($action, $data, $record)),
                Action::make('archive')
                    ->authorize(Ability::ManageCampaignsAndFunds)
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('gray')
                    ->visible(fn (Campaign $record): bool => ! $record->isArchived())
                    ->requiresConfirmation()
                    ->modalDescription('The campaign keeps its history and is no longer offered for new gifts.')
                    ->action(fn (Campaign $record, ArchiveRecordAction $archive) => $archive->archive($record)),
                Action::make('restore')
                    ->authorize(Ability::ManageCampaignsAndFunds)
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (Campaign $record): bool => $record->isArchived())
                    ->action(fn (Campaign $record, ArchiveRecordAction $archive) => $archive->restore($record)),
            ])
            ->defaultSort('starts_on', 'desc')
            ->emptyStateHeading('No campaigns yet');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCampaigns::route('/'),
        ];
    }

    /**
     * @return list<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'code'];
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
        if (! $record instanceof Campaign) {
            return [];
        }

        return array_filter(['Dates' => self::dates($record)]);
    }

    private static function dates(Campaign $campaign): ?string
    {
        return match (true) {
            $campaign->starts_on !== null && $campaign->ends_on !== null => $campaign->starts_on->format('M j, Y').' – '.$campaign->ends_on->format('M j, Y'),
            $campaign->starts_on !== null => 'From '.$campaign->starts_on->format('M j, Y'),
            $campaign->ends_on !== null => 'Until '.$campaign->ends_on->format('M j, Y'),
            default => null,
        };
    }
}
