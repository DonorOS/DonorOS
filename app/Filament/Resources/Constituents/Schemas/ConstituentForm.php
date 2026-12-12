<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Schemas;

use App\Enums\ConstituentType;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The form for creating or editing a constituent.
 *
 * A new record chooses its type and can be given a mailing address. An
 * existing one keeps its type: pass it and the choice is left out. Its
 * addresses are kept on its profile.
 */
final class ConstituentForm
{
    /**
     * @return list<Component>
     */
    public static function components(?ConstituentType $type = null): array
    {
        $isIndividual = fn (Get $get): bool => ($type ?? $get('type')) === ConstituentType::Individual;

        return [
            ToggleButtons::make('type')
                ->hiddenLabel()
                ->options(ConstituentType::class)
                ->default(ConstituentType::Individual)
                ->inline()
                ->required()
                ->live()
                ->visible($type === null),
            Grid::make(6)
                ->schema([
                    TextInput::make('prefix')->maxLength(50)->columnSpan(1),
                    TextInput::make('first_name')->label('First name')->maxLength(255)->columnSpan(2),
                    TextInput::make('last_name')->label('Last name')->maxLength(255)->requiredWithout('first_name')->columnSpan(2),
                    TextInput::make('suffix')->maxLength(50)->columnSpan(1),
                    TextInput::make('middle_name')->label('Middle name')->maxLength(255)->columnSpan(3),
                    TextInput::make('preferred_name')->label('Goes by')->maxLength(255)->columnSpan(3),
                ])
                ->visible($isIndividual),
            TextInput::make('organization_name')
                ->label('Organization name')
                ->required()
                ->maxLength(255)
                ->hidden($isIndividual),
            Grid::make(2)->schema([
                TextInput::make('email')
                    ->label('Primary email')
                    ->email()
                    ->maxLength(255),
                TextInput::make('phone')
                    ->label('Primary phone')
                    ->tel()
                    ->maxLength(50),
            ]),
            Fieldset::make('Mailing address')
                ->statePath('address')
                ->columns(1)
                ->schema(AddressForm::components(type: null, optional: true))
                ->visible($type === null),
            Fieldset::make('Preferences')
                ->columns(2)
                ->schema([
                    Toggle::make('do_not_email')->label('Do not email'),
                    Toggle::make('do_not_mail')->label('Do not mail'),
                    Toggle::make('do_not_call')->label('Do not call'),
                    Toggle::make('email_receipts_only')->label('Receipts by email only'),
                    Toggle::make('anonymous_donor')->label('Anonymous donor'),
                    Toggle::make('is_deceased')->label('Deceased')->visible($isIndividual),
                ]),
        ];
    }
}
