<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftBatches\Schemas;

use App\Enums\PaymentMethod;
use App\Filament\Forms\MoneyInput;
use App\Models\Campaign;
use App\Models\Fund;
use App\Services\Organization\OrganizationSettingsService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;

/**
 * A batch's header, used to open a batch and to change it while it is open.
 * `GiftBatchFormState` maps it to `GiftBatchData`.
 */
final class GiftBatchForm
{
    /**
     * @return list<Component>
     */
    public static function components(): array
    {
        return [
            TextInput::make('name')
                ->label('Batch name')
                ->placeholder('Monday mail')
                ->maxLength(255),
            Grid::make(2)->schema([
                DatePicker::make('deposit_date')
                    ->label('Deposit date')
                    ->helperText('Each gift starts with this date.')
                    ->default(fn (): string => today()->toDateString())
                    ->required(),
                Select::make('default_payment_method')
                    ->label('Payment method')
                    ->options(self::paymentMethods())
                    ->default(PaymentMethod::Check->value)
                    ->selectablePlaceholder(false)
                    ->required(),
                Select::make('default_fund_id')
                    ->label('Default fund')
                    ->options(fn (): array => Fund::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => Fund::query()->whereKey($value)->value('name'))
                    ->default(fn (): ?int => app(OrganizationSettingsService::class)->current()->default_fund_id)
                    ->searchable()
                    ->preload(),
                Select::make('default_campaign_id')
                    ->label('Default campaign')
                    ->options(fn (): array => Campaign::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => Campaign::query()->whereKey($value)->value('name'))
                    ->searchable()
                    ->preload(),
            ]),
            Fieldset::make('Control totals')
                ->columns(2)
                ->schema([
                    TextInput::make('expected_count')
                        ->label('Number of gifts')
                        ->helperText('From the tally sheet. Leave blank to enter without one.')
                        ->integer()
                        ->minValue(0)
                        ->inputMode('numeric'),
                    MoneyInput::make('expected_total')
                        ->label('Total')
                        ->helperText('The adding-machine total of the stack.'),
                ]),
        ];
    }

    /**
     * The methods a batch can start each row with. Stock and in-kind gifts
     * need a description, so they are entered one at a time.
     *
     * @return array<string, string>
     */
    private static function paymentMethods(): array
    {
        $methods = [];

        foreach (PaymentMethod::cases() as $method) {
            if (! $method->isNonCash()) {
                $methods[$method->value] = $method->getLabel();
            }
        }

        return $methods;
    }
}
