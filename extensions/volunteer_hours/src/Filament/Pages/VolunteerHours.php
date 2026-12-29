<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Filament\Pages;

use App\Enums\Ability;
use App\Filament\Concerns\BelongsToViewsAndReports;
use App\Filament\Concerns\RequiresAbility;
use App\Services\Extensions\RecordLinks;
use DonorOS\VolunteerHours\Actions\RemoveShiftAction;
use DonorOS\VolunteerHours\Models\Shift;
use DonorOS\VolunteerHours\Services\HoursService;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * Every shift, reached from the card on Views & Reports.
 *
 * `BelongsToViewsAndReports` keeps the page out of the sidebar and sets its
 * way back. `RequiresAbility` refuses whoever may not open it, even by its
 * address: hiding the card would not be enough.
 */
final class VolunteerHours extends Page implements HasTable
{
    use BelongsToViewsAndReports;
    use InteractsWithTable;
    use RequiresAbility;

    protected static ?string $title = 'Volunteer Hours';

    protected static ?string $slug = 'reports/volunteer-hours';

    protected string $view = 'donoros-volunteer-hours::volunteer-hours';

    protected static function ability(): Ability
    {
        return Ability::ViewConstituents;
    }

    public function getSubheading(): string
    {
        $hours = app(HoursService::class);
        $year = $hours->thisYear();
        $volunteers = $hours->volunteers($year);

        return $volunteers === 0
            ? 'No hours have been logged this fiscal year.'
            : "{$hours->format($hours->minutes($year))} this fiscal year, from ".($volunteers === 1 ? '1 person.' : "{$volunteers} people.");
    }

    public function table(Table $table): Table
    {
        return $table
            // The volunteer is loaded with the shifts, so that a page of rows runs one query and not one for each.
            ->query(fn () => Shift::query()->with('volunteer'))
            ->columns([
                TextColumn::make('worked_on')->label('Day')->date('M j, Y'),
                TextColumn::make('volunteer.display_name')
                    ->label('Volunteer')
                    ->weight('medium')
                    ->placeholder('No longer on file')
                    ->url(fn (Shift $record): ?string => $record->volunteer === null ? null : RecordLinks::constituent($record->volunteer)),
                TextColumn::make('activity')->label('What they did')->wrap()->searchable(),
                TextColumn::make('minutes')
                    ->label('Time')
                    ->alignEnd()
                    ->formatStateUsing(fn (int $state): string => app(HoursService::class)->format($state)),
            ])
            ->recordActions([
                Action::make('remove')
                    ->color('gray')
                    ->authorize(Ability::ManageConstituents)
                    ->requiresConfirmation()
                    ->modalHeading('Remove this shift?')
                    ->modalDescription('Do this when it was logged by mistake. It cannot be undone.')
                    ->modalSubmitActionLabel('Remove it')
                    ->action(fn (Shift $record, RemoveShiftAction $remove) => $remove->handle($record))
                    ->successNotificationTitle('Shift removed'),
            ])
            ->defaultSort(fn ($query) => $query->orderByDesc('worked_on')->orderByDesc('id'))
            ->paginated([25, 50, 100])
            ->emptyStateHeading('No hours yet')
            ->emptyStateDescription('Open a person\'s profile and choose Log volunteer hours under More.');
    }
}
