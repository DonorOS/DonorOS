<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Schemas;

use App\Enums\AffiliationRole;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;

/**
 * What a person's role at an organization is, asked the same way from the
 * person's profile and from the organization's. `AffiliationFormState`
 * turns the submitted values into `AffiliationData`.
 */
final class AffiliationForm
{
    /**
     * @return list<Component>
     */
    public static function components(): array
    {
        return [
            Grid::make(2)->schema([
                Select::make('role')
                    ->options(AffiliationRole::class)
                    ->default(AffiliationRole::Contact)
                    ->selectablePlaceholder(false)
                    ->required(),
                TextInput::make('title')
                    ->placeholder('Optional')
                    ->helperText('A job title, a board office, or the name of an advised fund.')
                    ->maxLength(255),
                DatePicker::make('started_on')
                    ->label('Started'),
                DatePicker::make('ended_on')
                    ->label('Ended')
                    ->helperText('Leave blank while the role is current.')
                    ->maxDate(fn (): string => today()->toDateString())
                    ->live(),
            ]),
            Toggle::make('is_primary_contact')
                ->label('Primary contact')
                ->helperText('The person to reach the organization through. Takes the place of the one it has now.')
                ->hidden(fn (Get $get): bool => filled($get('ended_on'))),
        ];
    }
}
