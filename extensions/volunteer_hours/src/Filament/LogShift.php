<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Filament;

use App\Enums\Ability;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\User;
use DonorOS\VolunteerHours\Actions\LogShiftAction;
use DonorOS\VolunteerHours\Services\HoursService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * The button on a profile that logs a shift.
 *
 * It takes what was typed, calls the action, and shows the result. The
 * rules are the action's: they hold whoever calls it.
 */
final class LogShift
{
    public static function action(Constituent $volunteer): Action
    {
        // An action is named `ext_<slug>_<name>`, so that no two extensions clash.
        return Action::make('ext_volunteer_hours_log')
            ->label('Log volunteer hours')
            ->icon(Heroicon::OutlinedClock)
            // This hides the button, and refuses a call that is made anyway.
            ->authorize(Ability::ManageConstituents)
            ->modalWidth(Width::Medium)
            ->modalHeading('Log volunteer hours')
            ->modalSubmitActionLabel('Log the shift')
            ->schema([
                DatePicker::make('worked_on')
                    ->label('Day')
                    ->default(fn (): string => today()->toDateString())
                    ->maxDate(fn (): string => today()->toDateString())
                    ->required(),
                // Two whole numbers, so that no fraction of an hour is ever a float.
                Grid::make(2)->schema([
                    TextInput::make('hours')->integer()->minValue(0)->maxValue(24)->default(2)->required(),
                    TextInput::make('minutes')->integer()->minValue(0)->maxValue(59)->default(0)->required(),
                ]),
                TextInput::make('activity')
                    ->label('What they did')
                    ->placeholder('Packing boxes')
                    ->maxLength(LogShiftAction::ACTIVITY_LENGTH)
                    ->required(),
            ])
            ->action(function (array $data, Action $action, LogShiftAction $log, HoursService $hours, Component $livewire) use ($volunteer): void {
                $user = Auth::user();

                try {
                    $shift = $log->handle(
                        $volunteer,
                        (string) $data['worked_on'],
                        (int) $data['hours'] * 60 + (int) $data['minutes'],
                        (string) $data['activity'],
                        $user instanceof User ? $user : null,
                    );
                } catch (InvariantViolationException $exception) {
                    // A refused rule is shown, and the form stays open with what was typed.
                    Notification::make()->danger()->title(e($exception->getMessage()))->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title(e("{$hours->format($shift->minutes)} logged"))->send();

                // Tells the section on the same page to draw itself again.
                $livewire->dispatch('volunteer-hours-changed');
            });
    }
}
