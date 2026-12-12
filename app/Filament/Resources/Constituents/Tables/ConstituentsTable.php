<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Tables;

use App\Enums\ConstituentType;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Tables\MoneyColumn;
use App\Models\Constituent;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * People and organizations, with their lifetime hard-credited giving.
 */
final class ConstituentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('display_name')
                    ->label('Name')
                    ->weight('medium')
                    ->description(fn (Constituent $record): ?string => $record->primaryEmail?->email)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn('constituents.id', Constituent::query()->search($search)->select('constituents.id')))
                    ->sortable(['sort_name']),
                TextColumn::make('type')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('household.name')
                    ->label('Household')
                    ->state(fn (Constituent $record): ?string => self::sharedHousehold($record))
                    ->icon(Heroicon::OutlinedUsers)
                    ->placeholder('—'),
                MoneyColumn::make('lifetime_cents')
                    ->label('Lifetime giving')
                    ->sortable(),
                TextColumn::make('last_gift_on')
                    ->label('Last gift')
                    ->date('M j, Y')
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('archived_at')
                    ->label('Archived')
                    ->date('M j, Y')
                    ->badge()
                    ->color('gray')
                    ->placeholder('')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->options(ConstituentType::class),
                TernaryFilter::make('archived')
                    ->label('Records')
                    ->placeholder('In use')
                    ->trueLabel('Archived')
                    ->falseLabel('All')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('archived_at'),
                        false: fn (Builder $query): Builder => $query,
                        blank: fn (Builder $query): Builder => $query->whereNull('archived_at'),
                    ),
            ])
            ->defaultSort('sort_name')
            ->searchPlaceholder('Search by name or email')
            ->paginated([25, 50, 100])
            ->recordUrl(fn (Constituent $record): string => ConstituentResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('No one here yet')
            ->emptyStateDescription('Add the first person or organization.');
    }

    /**
     * The household's name when the person shares it with someone else.
     */
    private static function sharedHousehold(Constituent $constituent): ?string
    {
        $household = $constituent->household;

        return $household !== null && (int) $household->getAttribute('members_count') > 1
            ? $household->name
            : null;
    }
}
