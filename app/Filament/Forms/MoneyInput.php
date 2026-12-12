<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Services\Money\MoneyService;
use Closure;
use Filament\Forms\Components\TextInput;

/**
 * A text input for an amount of money.
 *
 * The form holds what was typed, such as `1,250.00`. On submit the field
 * hands over an integer number of cents. The text is parsed digit by digit
 * by `MoneyService`, so the amount never passes through a float.
 */
final class MoneyInput extends TextInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->prefix('$')
            ->inputMode('decimal')
            ->placeholder('0.00')
            ->autocomplete(false)
            ->afterStateHydrated(function (MoneyInput $component, mixed $state): void {
                if (is_int($state)) {
                    $component->state(app(MoneyService::class)->toDecimal($state));
                }
            })
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if (filled($value) && ! app(MoneyService::class)->isValid((string) $value)) {
                    $fail('Enter an amount such as 1,250.00.');
                }
            })
            ->dehydrateStateUsing(fn (mixed $state): ?int => self::cents($state));
    }

    /**
     * The cents in a field's raw state, or null while it is blank or not yet
     * a valid amount. For live figures such as a running remainder.
     */
    public static function cents(mixed $state): ?int
    {
        if (is_int($state)) {
            return $state;
        }

        $money = app(MoneyService::class);

        return is_string($state) && $money->isValid($state) ? $money->toCents($state) : null;
    }
}
