<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ImportDateOrder;
use App\Enums\PaymentMethod;
use App\Services\Money\MoneyService;
use Carbon\CarbonImmutable;

/**
 * Reads the values people type into spreadsheets: amounts with currency
 * signs and commas, dates in the usual shapes, yes and no in their many
 * spellings. A value that cannot be read comes back as null, for the row
 * to be set aside with a reason. Nothing is guessed.
 */
final class ImportValueParser
{
    private const array MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    private const array YES = ['yes', 'y', 'true', 't', '1', 'x', 'on', 'checked', '✓', '✔'];

    private const array NO = ['no', 'n', 'false', 'f', '0', 'off', 'unchecked'];

    private const array OUT_OF_USE = ['archived', 'inactive', 'closed', 'retired', 'ended', 'discontinued'];

    private const array IN_USE = ['active', 'open', 'current', 'inuse'];

    private const array PAYMENT_METHODS = [
        'check' => PaymentMethod::Check, 'cheque' => PaymentMethod::Check, 'ck' => PaymentMethod::Check, 'chk' => PaymentMethod::Check,
        'personalcheck' => PaymentMethod::Check, 'businesscheck' => PaymentMethod::Check, 'moneyorder' => PaymentMethod::Check,
        'cashierscheck' => PaymentMethod::Check, 'cashiercheck' => PaymentMethod::Check, 'cashierscheque' => PaymentMethod::Check,
        'cash' => PaymentMethod::Cash, 'currency' => PaymentMethod::Cash,
        'card' => PaymentMethod::Card, 'creditcard' => PaymentMethod::Card, 'credit' => PaymentMethod::Card, 'cc' => PaymentMethod::Card,
        'debitcard' => PaymentMethod::Card, 'debit' => PaymentMethod::Card, 'visa' => PaymentMethod::Card, 'mastercard' => PaymentMethod::Card,
        'amex' => PaymentMethod::Card, 'americanexpress' => PaymentMethod::Card, 'discover' => PaymentMethod::Card,
        'creditdebitcard' => PaymentMethod::Card, 'creditcardonline' => PaymentMethod::Card, 'creditcardoffline' => PaymentMethod::Card,
        'applepay' => PaymentMethod::Card, 'googlepay' => PaymentMethod::Card, 'digitalwallet' => PaymentMethod::Card,
        'ach' => PaymentMethod::Ach, 'eft' => PaymentMethod::Ach, 'echeck' => PaymentMethod::Ach, 'banktransfer' => PaymentMethod::Ach,
        'bank' => PaymentMethod::Ach, 'bankaccount' => PaymentMethod::Ach, 'usbankaccount' => PaymentMethod::Ach, 'bankdraft' => PaymentMethod::Ach, 'directdebit' => PaymentMethod::Ach, 'wire' => PaymentMethod::Ach,
        'wiretransfer' => PaymentMethod::Ach, 'electronicfundstransfer' => PaymentMethod::Ach,
        'daf' => PaymentMethod::Daf, 'donoradvisedfund' => PaymentMethod::Daf, 'dafgrant' => PaymentMethod::Daf, 'dafpay' => PaymentMethod::Daf,
        'stock' => PaymentMethod::Stock, 'stocks' => PaymentMethod::Stock, 'securities' => PaymentMethod::Stock, 'security' => PaymentMethod::Stock,
        'inkind' => PaymentMethod::InKind, 'giftinkind' => PaymentMethod::InKind, 'gik' => PaymentMethod::InKind, 'noncash' => PaymentMethod::InKind,
        'other' => PaymentMethod::Other, 'unknown' => PaymentMethod::Other, 'online' => PaymentMethod::Other, 'paypal' => PaymentMethod::Other,
        'venmo' => PaymentMethod::Other, 'cashapp' => PaymentMethod::Other, 'zelle' => PaymentMethod::Other, 'stripe' => PaymentMethod::Other,
        'square' => PaymentMethod::Other, 'offline' => PaymentMethod::Other, 'crypto' => PaymentMethod::Other, 'cryptocurrency' => PaymentMethod::Other,
    ];

    private const array COUNTRIES = [
        'unitedstates' => 'US', 'unitedstatesofamerica' => 'US', 'usa' => 'US', 'america' => 'US',
        'canada' => 'CA', 'mexico' => 'MX', 'unitedkingdom' => 'GB', 'uk' => 'GB', 'greatbritain' => 'GB', 'england' => 'GB',
        'scotland' => 'GB', 'wales' => 'GB', 'ireland' => 'IE', 'australia' => 'AU', 'newzealand' => 'NZ', 'germany' => 'DE',
        'france' => 'FR', 'spain' => 'ES', 'italy' => 'IT', 'netherlands' => 'NL', 'switzerland' => 'CH', 'sweden' => 'SE',
        'norway' => 'NO', 'denmark' => 'DK', 'japan' => 'JP', 'india' => 'IN', 'israel' => 'IL', 'southafrica' => 'ZA',
        'brazil' => 'BR', 'puertorico' => 'PR',
    ];

    /**
     * The signs written beside an amount, and the currencies each may stand
     * for. A dollar sign is written by so many that it names none, and is
     * read whatever the organization's currency, as it always was.
     */
    private const array CURRENCY_SIGNS = [
        '$' => [], '¥' => ['JPY', 'CNY'], '£' => ['GBP'], '€' => ['EUR'], '₹' => ['INR'], '₪' => ['ILS'], '₩' => ['KRW'], '₱' => ['PHP'],
        '₦' => ['NGN'], '₺' => ['TRY'], '₫' => ['VND'], '฿' => ['THB'], '₴' => ['UAH'],
    ];

    public function __construct(
        private readonly MoneyService $money,
    ) {}

    /**
     * An amount in cents. "$1,250.00", "1250", "£50", and "USD 50" are all
     * read. A minus sign before or after the amount, on either side of its
     * currency sign, or parentheses around it, make the amount negative.
     * Anything else, such as one parenthesis without the other, is not an
     * amount: whether it is negative decides whether a gift is a refund.
     */
    public function money(string $value): ?int
    {
        $value = (string) preg_replace('/^[A-Za-z]{3}\s+|\s+[A-Za-z]{3}$/', '', trim($value));
        $value = (string) preg_replace(['/\s+/u', '/\x{2212}/u'], ['', '-'], $value);
        $value = (string) preg_replace('/['.preg_quote(implode('', array_keys(self::CURRENCY_SIGNS)), '/').']/u', '', $value, 1);

        if (preg_match('/^(?:\((?<within>[\d.,]+)\)|-(?<after>[\d.,]+)|(?<before>[\d.,]+)-|(?<plain>[\d.,]+))$/', $value, $read, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $digits = $read['within'] ?? $read['after'] ?? $read['before'] ?? $read['plain'];

        if (! $this->money->isValid($digits)) {
            return null;
        }

        return $read['plain'] === null ? -$this->money->toCents($digits) : $this->money->toCents($digits);
    }

    /**
     * The currencies an amount names beside its figure: a three-letter code
     * before or after it, as in "EUR 100.00", and a currency sign, as in
     * "£100.00". A sign that more than one currency writes stands for the
     * organization's when that is one of them, and for all of them
     * otherwise, as in "JPY or CNY".
     *
     * @return list<string>
     */
    public function currenciesBeside(string $amount, string $organizationCurrency): array
    {
        $named = [];

        if (preg_match('/^\s*([A-Za-z]{3})\s|\s([A-Za-z]{3})\s*$/', $amount, $code) === 1) {
            $named[] = mb_strtoupper($code[1] !== '' ? $code[1] : $code[2]);
        }

        foreach (self::CURRENCY_SIGNS as $sign => $currencies) {
            if ($currencies !== [] && str_contains($amount, (string) $sign)) {
                $named[] = in_array($organizationCurrency, $currencies, true) ? $organizationCurrency : implode(' or ', $currencies);
            }
        }

        return $named;
    }

    /**
     * The currency an amount names that is not the organization's, or null
     * when it names none, or only the organization's. An import converts
     * nothing, so such an amount cannot be taken as it stands.
     */
    public function otherCurrencyBeside(string $amount, string $organizationCurrency): ?string
    {
        return array_find($this->currenciesBeside($amount, $organizationCurrency), fn (string $currency): bool => $currency !== $organizationCurrency);
    }

    /**
     * A date as YYYY-MM-DD. Read are 3/15/2024 and 3/15/24 in the order
     * given, 2024-03-15, 20240315, March 15, 2024, 15-Mar-2024, and the day
     * number a spreadsheet shows for a date that lost its format. A time
     * after the date is dropped.
     */
    public function date(string $value, ImportDateOrder $order = ImportDateOrder::MonthFirst, ?CarbonImmutable $today = null): ?string
    {
        $value = trim((string) preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?(\.\d+)?\s*([AaPp]\.?[Mm]\.?)?\s*(Z|UTC|GMT|[+-]\d{2}:?\d{2})?$/', '', trim($value)));
        $currentYear = (int) ($today ?? CarbonImmutable::now())->year;
        $year = $month = $day = null;

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $value, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/', $value, $m) === 1) {
            [$month, $day] = $order === ImportDateOrder::MonthFirst ? [(int) $m[1], (int) $m[2]] : [(int) $m[2], (int) $m[1]];
            $year = $this->year($m[3], $currentYear);
        } elseif (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[ \-]([A-Za-z]{3,9})\.?,?[ \-](\d{2}|\d{4})$/', $value, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], $this->month($m[2]), $this->year($m[3], $currentYear)];
        } elseif (preg_match('/^([A-Za-z]{3,9})\.? (\d{1,2})(?:st|nd|rd|th)?,? (\d{2}|\d{4})$/', $value, $m) === 1) {
            [$month, $day, $year] = [$this->month($m[1]), (int) $m[2], $this->year($m[3], $currentYear)];
        } elseif (preg_match('/^\d{5}$/', $value) === 1 && (int) $value >= 20_000 && (int) $value <= 80_000) {
            return CarbonImmutable::create(1899, 12, 30)?->addDays((int) $value)->toDateString();
        }

        if ($year === null || $month === null || $year < 1900 || $year > 2200 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Which way round a file writes its dates, from the dates themselves: a
     * first number over 12 can only be a day, and a second number over 12
     * means the month comes first. Null when the dates do not say, or
     * disagree.
     *
     * @param  iterable<string>  $values
     */
    public function dateOrder(iterable $values): ?ImportDateOrder
    {
        $dayFirst = $monthFirst = false;

        foreach ($values as $value) {
            if (preg_match('/^\s*(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})\b/', $value, $m) !== 1) {
                continue;
            }

            $dayFirst = $dayFirst || (int) $m[1] > 12;
            $monthFirst = $monthFirst || (int) $m[2] > 12;
        }

        return match (true) {
            $dayFirst && ! $monthFirst => ImportDateOrder::DayFirst,
            $monthFirst && ! $dayFirst => ImportDateOrder::MonthFirst,
            default => null,
        };
    }

    /**
     * Yes or no. Null when the value is neither.
     */
    public function boolean(string $value): ?bool
    {
        $value = mb_strtolower(trim($value));

        return match (true) {
            in_array($value, self::YES, true) => true,
            in_array($value, self::NO, true) => false,
            default => null,
        };
    }

    /**
     * Whether a fund or a campaign is out of use, from a column that says
     * it is archived, a column that says it is in use, or both. Either may
     * hold yes or no, or a word such as "inactive". Blank says nothing.
     *
     * @param  list<string>  $issues
     */
    public function archived(?string $archived, ?string $active, array &$issues): bool
    {
        $isArchived = false;

        foreach ([[$archived, true, 'Archived'], [$active, false, 'In use']] as [$value, $yesMeansArchived, $label]) {
            if ($value === null) {
                continue;
            }

            $answer = match (true) {
                in_array($this->key($value), self::OUT_OF_USE, true) => true,
                in_array($this->key($value), self::IN_USE, true) => false,
                $this->boolean($value) !== null => $this->boolean($value) === $yesMeansArchived,
                default => null,
            };

            if ($answer === null) {
                $issues[] = "\"{$value}\" under {$label} is not yes or no.";
            }

            $isArchived = $isArchived || $answer === true;
        }

        return $isArchived;
    }

    public function paymentMethod(string $value): ?PaymentMethod
    {
        return self::PAYMENT_METHODS[$this->key($value)] ?? PaymentMethod::tryFrom(mb_strtolower(trim($value)));
    }

    /**
     * A country as its two-letter code, from the code or a common name.
     */
    public function country(string $value): ?string
    {
        $value = trim($value, " .\t");

        if (preg_match('/^[A-Za-z]{2}$/', $value) === 1) {
            return mb_strtoupper($value);
        }

        return self::COUNTRIES[$this->key($value)] ?? null;
    }

    /**
     * A postal code as typed, except that a United States ZIP code a
     * spreadsheet stripped of its leading zeros gets them back.
     */
    public function postalCode(string $value, string $country): string
    {
        $value = trim($value);

        if ($country !== 'US') {
            return $value;
        }

        return match (1) {
            preg_match('/^\d{3,4}$/', $value) => str_pad($value, 5, '0', STR_PAD_LEFT),
            preg_match('/^\d{7,8}$/', $value) => substr_replace(str_pad($value, 9, '0', STR_PAD_LEFT), '-', 5, 0),
            preg_match('/^(\d{3,4})-(\d{4})$/', $value, $m) => str_pad($m[1], 5, '0', STR_PAD_LEFT).'-'.$m[2],
            default => $value,
        };
    }

    /**
     * A person's name in parts, from "Ada Lovelace" or "Lovelace, Ada".
     *
     * @return array{first: string|null, last: string|null}
     */
    public function name(string $value): array
    {
        $value = trim($value);

        if (str_contains($value, ',')) {
            [$last, $first] = array_map(trim(...), explode(',', $value, 2));

            return ['first' => $first === '' ? null : $first, 'last' => $last === '' ? null : $last];
        }

        $position = mb_strrpos($value, ' ');

        if ($position === false) {
            return ['first' => null, 'last' => $value === '' ? null : $value];
        }

        return ['first' => trim(mb_substr($value, 0, $position)), 'last' => trim(mb_substr($value, $position + 1))];
    }

    /**
     * A value as it is compared: lower case, letters and digits only.
     */
    public function key(string $value): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($value));
    }

    private function month(string $name): ?int
    {
        return self::MONTHS[mb_strtolower(mb_substr($name, 0, 3))] ?? null;
    }

    /**
     * A two-digit year is in this century up to this year, and in the last
     * century after that.
     */
    private function year(string $value, int $currentYear): int
    {
        if (strlen($value) === 4) {
            return (int) $value;
        }

        $year = intdiv($currentYear, 100) * 100 + (int) $value;

        return $year > $currentYear ? $year - 100 : $year;
    }
}
