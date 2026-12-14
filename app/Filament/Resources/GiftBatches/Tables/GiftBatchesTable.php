<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftBatches\Tables;

use App\Enums\GiftBatchStatus;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Tables\MoneyColumn;
use App\Models\GiftBatch;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class GiftBatchesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Batch')
                    ->state(fn (GiftBatch $record): string => $record->name ?? "Batch {$record->id}")
                    ->description(fn (GiftBatch $record): ?string => $record->created_via === null ? null : "via {$record->created_via}")
                    ->weight('medium')
                    ->searchable(),
                TextColumn::make('deposit_date')
                    ->label('Deposit date')
                    ->date('M j, Y')
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('gifts_count')
                    ->label('Gifts')
                    ->alignEnd()
                    ->description(fn (GiftBatch $record): ?string => $record->expected_count === null ? null : "of {$record->expected_count}"),
                MoneyColumn::make('gifts_sum_amount_cents')
                    ->label('Total')
                    ->default(0),
                MoneyColumn::make('expected_total_cents')
                    ->label('Control total')
                    ->placeholder('—'),
                TextColumn::make('posted_at')
                    ->label('Posted')
                    ->date('M j, Y')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(GiftBatchStatus::class),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('id'))
            ->paginated([25, 50, 100])
            ->recordUrl(fn (GiftBatch $record): string => GiftBatchResource::getUrl('enter', ['record' => $record]))
            ->emptyStateHeading('No batches yet')
            ->emptyStateDescription('Open a batch to enter a stack of checks. Each one is saved as you go.');
    }
}
