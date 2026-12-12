<?php

declare(strict_types=1);

namespace App\Services\Money;

use InvalidArgumentException;
use NumberFormatter;

/**
 * Converts between integer cents and the decimal amounts people read and
 * type. Every conversion works on digits, so no amount passes through a
 * float.
 */
final class MoneyService
{
    /**
     * An amount as typed: digits, optional thousands separators, and at most
     * two decimal places. A leading currency symbol and spaces are ignored.
     */
    private const string PATTERN = '/^(?<whole>\d{1,3}(?:,\d{3})+|\d+)(?:\.(?<fraction>\d{1,2}))?$/';

    /**
     * The largest whole amount accepted, which keeps the cents inside a
     * 64-bit integer with room to add amounts together.
     */
    private const int MAX_WHOLE_DIGITS = 13;

    /** @var array<string, string> */
    private array $symbols = [];

    /**
     * Whether the text is an amount that `toCents()` accepts.
     */
    public function isValid(?string $amount): bool
    {
        return $this->parse($amount) !== null;
    }

    /**
     * The amount in cents.
     *
     * @throws InvalidArgumentException
     */
    public function toCents(?string $amount): int
    {
        return $this->parse($amount)
            ?? throw new InvalidArgumentException('Enter an amount such as 1,250.00.');
    }

    /**
     * The amount as a plain decimal, such as `1250.00`, for an input field.
     */
    public function toDecimal(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }

    /**
     * The amount for display, such as `$1,250.00` or `-$40.00`.
     */
    public function format(int $cents, string $currency = 'USD'): string
    {
        return sprintf(
            '%s%s%s.%02d',
            $cents < 0 ? '-' : '',
            $this->symbol($currency),
            $this->group((string) intdiv(abs($cents), 100)),
            abs($cents) % 100,
        );
    }

    /**
     * The amount for display without cents when it is a whole number, such
     * as `$1,250`. For headline figures.
     */
    public function formatCompact(int $cents, string $currency = 'USD'): string
    {
        return $cents % 100 === 0
            ? substr($this->format($cents, $currency), 0, -3)
            : $this->format($cents, $currency);
    }

    /**
     * How much of the whole a part is, as a whole percentage rounded down.
     * A goal that has been passed reads as more than 100.
     */
    public function percentOf(int $partCents, int $wholeCents): int
    {
        if ($wholeCents <= 0 || $partCents <= 0) {
            return 0;
        }

        return intdiv($partCents * 100, $wholeCents);
    }

    private function parse(?string $amount): ?int
    {
        $amount = preg_replace('/[\s$]/u', '', (string) $amount) ?? '';

        if (preg_match(self::PATTERN, $amount, $matches) !== 1) {
            return null;
        }

        $whole = ltrim(str_replace(',', '', $matches['whole']), '0');

        if (strlen($whole) > self::MAX_WHOLE_DIGITS) {
            return null;
        }

        return (int) $whole * 100 + (int) str_pad($matches['fraction'] ?? '', 2, '0');
    }

    /**
     * Insert thousands separators into a run of digits.
     */
    private function group(string $digits): string
    {
        return strrev(implode(',', str_split(strrev($digits), 3)));
    }

    private function symbol(string $currency): string
    {
        return $this->symbols[$currency] ??= (function () use ($currency): string {
            $symbol = (new NumberFormatter("en_US@currency={$currency}", NumberFormatter::CURRENCY))
                ->getSymbol(NumberFormatter::CURRENCY_SYMBOL);

            return $symbol === $currency ? "{$currency} " : $symbol;
        })();
    }
}
