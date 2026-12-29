<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gifts\Schemas;

use App\Enums\PaymentMethod;
use App\Enums\SoftCreditType;
use App\Enums\TributeType;
use App\Filament\Forms\ConstituentSelect;
use App\Filament\Forms\MoneyInput;
use App\Models\Campaign;
use App\Models\Fund;
use App\Services\Money\MoneyService;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The gift entry form, shared by Quick Gift, draft editing, and adjustment.
 *
 * The everyday fields come first. Splits, soft credits, a tribute, and a
 * tax-deductible override each open from a toggle. `GiftFormState` turns the
 * submitted values into `GiftData`.
 */
final class GiftForm
{
    /**
     * The whole form: the entry and who is recognized for it. A gift from a
     * donor-advised fund offers to recognize who advises it.
     *
     * @return list<Component>
     */
    public static function components(): array
    {
        return [...self::accounting(), AdvisorCredit::make(), ...self::attribution()];
    }

    /**
     * What reaches the ledger: donor, amount, date, payment, designations,
     * and the tax-deductible amount.
     *
     * @return list<Component>
     */
    public static function accounting(): array
    {
        return [
            ConstituentSelect::make('donor_id')
                ->label('Donor')
                ->required()
                ->live(),
            Grid::make(2)->schema([
                MoneyInput::make('amount')
                    ->required()
                    ->live(onBlur: true),
                DatePicker::make('gift_date')
                    ->label('Gift date')
                    ->required()
                    ->default(fn (): string => today()->toDateString()),
                Select::make('payment_method')
                    ->label('Payment method')
                    ->options(PaymentMethod::class)
                    ->default(PaymentMethod::Check)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),
                TextInput::make('check_number')
                    ->label('Check number')
                    ->maxLength(32)
                    ->extraInputAttributes(['class' => 'font-mono'])
                    ->visible(fn (Get $get): bool => $get('payment_method') === PaymentMethod::Check),
            ]),
            Grid::make(2)
                ->schema([
                    self::fundSelect()->required(),
                    self::campaignSelect(),
                ])
                ->hidden(fn (Get $get): bool => (bool) $get('split')),
            Toggle::make('split')
                ->label('Split across funds')
                ->live(),
            Group::make([
                Repeater::make('designations')
                    ->hiddenLabel()
                    ->schema([
                        self::fundSelect()->required(),
                        self::campaignSelect(),
                        MoneyInput::make('amount')->required()->live(onBlur: true),
                    ])
                    ->columns(3)
                    ->defaultItems(2)
                    ->minItems(2)
                    ->reorderable(false)
                    ->addActionLabel('Add a fund')
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        $giftCents = MoneyInput::cents($get('amount'));
                        $remainingCents = GiftFormState::remainingCents($giftCents, is_array($value) ? $value : []);

                        if ($giftCents === null || $remainingCents === null || $remainingCents === 0) {
                            return;
                        }

                        $money = app(MoneyService::class);

                        $fail(sprintf(
                            'The designations total %s, but the gift is %s.',
                            $money->format($giftCents - $remainingCents),
                            $money->format($giftCents),
                        ));
                    }),
                TextEntry::make('remaining')
                    ->label('Left to designate')
                    ->state(fn (Get $get): string => self::remainder(
                        MoneyInput::cents($get('amount')),
                        is_array($get('designations')) ? $get('designations') : [],
                    ))
                    ->extraAttributes(['class' => 'tabular-nums']),
            ])->visible(fn (Get $get): bool => (bool) $get('split')),
            Toggle::make('has_tax_override')
                ->label('Benefits received or not fully deductible')
                ->live(),
            Grid::make(2)
                ->schema([
                    MoneyInput::make('fair_market_value')
                        ->label('Fair market value of benefits')
                        ->helperText('What the donor received in return, such as a dinner.'),
                    MoneyInput::make('tax_deductible')
                        ->label('Tax-deductible amount')
                        ->helperText('Leave blank for the gift less the benefits. Enter 0 for none.'),
                ])
                ->visible(fn (Get $get): bool => (bool) $get('has_tax_override')),
        ];
    }

    /**
     * Who is recognized for the gift and how it is described. These stay
     * editable after the gift is posted.
     *
     * @return list<Component>
     */
    public static function attribution(): array
    {
        return [
            Toggle::make('has_soft_credits')
                ->label('Soft credits')
                ->live(),
            Repeater::make('soft_credits')
                ->hiddenLabel()
                ->schema([
                    ConstituentSelect::make('constituent_id')
                        ->label('Credit to')
                        ->required(),
                    Select::make('type')
                        ->label('Role')
                        ->options(SoftCreditType::class)
                        ->default(SoftCreditType::Other)
                        ->selectablePlaceholder(false)
                        ->required(),
                    MoneyInput::make('amount')
                        ->placeholder('Full gift'),
                ])
                ->columns(3)
                ->defaultItems(1)
                ->minItems(1)
                ->reorderable(false)
                ->addActionLabel('Add a soft credit')
                ->visible(fn (Get $get): bool => (bool) $get('has_soft_credits')),
            Toggle::make('has_tribute')
                ->label('Tribute')
                ->live(),
            Grid::make(2)
                ->schema([
                    ToggleButtons::make('tribute_type')
                        ->hiddenLabel()
                        ->options(TributeType::class)
                        ->default(TributeType::InHonorOf)
                        ->inline()
                        ->required()
                        ->columnSpanFull(),
                    TextInput::make('honoree_name')
                        ->label('Honoree')
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),
                    TextInput::make('notifyee_name')
                        ->label('Notify')
                        ->maxLength(255),
                    TextInput::make('notifyee_email')
                        ->label('Notify by email')
                        ->email()
                        ->maxLength(255),
                ])
                ->visible(fn (Get $get): bool => (bool) $get('has_tribute')),
            Toggle::make('is_anonymous')
                ->label('Anonymous gift'),
            Textarea::make('memo')
                ->rows(2)
                ->maxLength(2000),
        ];
    }

    /**
     * The running remainder under a split, in words.
     *
     * @param  array<array-key, mixed>  $designations
     */
    public static function remainder(?int $giftCents, array $designations): string
    {
        $remainingCents = GiftFormState::remainingCents($giftCents, $designations);
        $money = app(MoneyService::class);

        return match (true) {
            $remainingCents === null => 'Enter the gift amount',
            $remainingCents === 0 => 'Fully designated',
            $remainingCents > 0 => $money->format($remainingCents).' left to designate',
            default => $money->format(-$remainingCents).' over the gift amount',
        };
    }

    private static function fundSelect(): Select
    {
        return Select::make('fund_id')
            ->label('Fund')
            ->options(fn (): array => Fund::query()->active()->orderBy('name')->pluck('name', 'id')->all())
            ->getOptionLabelUsing(fn (mixed $value): ?string => Fund::query()->whereKey($value)->value('name'))
            ->searchable()
            ->preload();
    }

    private static function campaignSelect(): Select
    {
        return Select::make('campaign_id')
            ->label('Campaign')
            ->options(fn (): array => Campaign::query()->active()->orderBy('name')->pluck('name', 'id')->all())
            ->getOptionLabelUsing(fn (mixed $value): ?string => Campaign::query()->whereKey($value)->value('name'))
            ->searchable()
            ->preload();
    }
}
