<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Schemas;

use App\Enums\AddressType;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;

/**
 * The fields of a postal address.
 *
 * Adding and editing an address ask for its type. A new constituent's form
 * leaves the type out and makes the whole address optional: the street
 * address is needed only once another part has been filled in.
 */
final class AddressForm
{
    /**
     * @param  AddressType|null  $type  The type offered first, or null to leave the choice out.
     * @return list<Component>
     */
    public static function components(?AddressType $type = AddressType::Home, bool $optional = false): array
    {
        $street = TextInput::make('line1')
            ->label('Street address')
            ->maxLength(255);

        return [
            $optional ? $street->requiredWith('line2,city,region,postal_code') : $street->required(),
            TextInput::make('line2')
                ->label('Apartment, suite, or unit')
                ->maxLength(255),
            Grid::make(4)->schema([
                TextInput::make('city')->maxLength(120)->columnSpan(2),
                TextInput::make('region')->label('State or province')->maxLength(64),
                TextInput::make('postal_code')->label('Postal code')->maxLength(20),
            ]),
            Grid::make(4)->schema([
                TextInput::make('country')
                    ->helperText('A two-letter code, such as US or CA.')
                    ->default('US')
                    ->required()
                    ->alpha()
                    ->length(2),
                Select::make('type')
                    ->options(AddressType::class)
                    ->default($type)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->visible($type !== null),
            ]),
        ];
    }
}
