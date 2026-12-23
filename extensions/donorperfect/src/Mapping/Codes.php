<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Mapping;

/**
 * What an organization's codes mean. DonorPerfect comes with some, such as
 * CK for a check, and each organization adds its own, which only their
 * descriptions explain. A description is read first, and then the code.
 */
final class Codes
{
    /**
     * What DonorPerfect writes on the main gift of a split in place of a
     * code, to say that each part has its own.
     */
    private const string SEE_THE_PARTS = 'SEE_SPLIT';

    /**
     * A General Ledger, campaign, or solicitation code, or blank when what
     * stands there names none.
     */
    public static function named(string $code): string
    {
        return strcasecmp($code, self::SEE_THE_PARTS) === 0 ? '' : $code;
    }

    /**
     * How a gift was paid, by the words of the description. The first that
     * fits is taken.
     */
    private const array PAID_BY_WORDS = [
        'daf' => '/donor[\s-]*advised|\bdaf\b/i',
        'in_kind' => '/\bin[\s-]*kind\b|\bgik\b/i',
        'stock' => '/\bstocks?\b|\bsecurit(?:y|ies)\b/i',
        'ach' => '/\be-?che(?:ck|que)|\bach\b|\beft\b|\bwire\b|\bdirect debit\b|\bbank (?:account|transfer|draft)\b/i',
        'check' => '/\bche(?:ck|que)s?\b|\bmoney order\b/i',
        'card' => '/\bcredit\b|\bdebit\b|\bcards?\b|\bvisa\b|\bmaster\s?card\b|\bamex\b|\bamerican express\b|\bdiscover\b|\bapple pay\b|\bgoogle pay\b/i',
        'cash' => '/\bcash\b(?! app)/i',
    ];

    private const array PAID_BY_CODE = [
        'CK' => 'check', 'CHECK' => 'check', 'CHK' => 'check',
        'CA' => 'cash', 'CASH' => 'cash',
        'CC' => 'card', 'VISA' => 'card', 'MC' => 'card', 'AMEX' => 'card', 'DISC' => 'card',
        'ACH' => 'ach', 'EFT' => 'ach',
        'IK' => 'in_kind', 'GIK' => 'in_kind',
        'STOCK' => 'stock',
        'DAF' => 'daf',
    ];

    /**
     * A gift's type as a payment method DonorOS keeps. Any other is
     * recorded as other, and a blank one stays blank, for the choice made
     * when the migration starts.
     */
    public static function paymentMethod(string $code, string $description): string
    {
        if ($code === '') {
            return '';
        }

        foreach (self::PAID_BY_WORDS as $method => $words) {
            if (preg_match($words, $description) === 1) {
                return $method;
            }
        }

        return self::PAID_BY_CODE[strtoupper($code)] ?? 'other';
    }

    /**
     * Whether a reason for no mail says that the address is wrong, and not
     * that the donor asked for none. An organization may give one of
     * DonorPerfect's codes a meaning of its own, so the code speaks only
     * where nothing describes it.
     */
    public static function saysAddressIsBad(string $code, string $description): bool
    {
        return self::isDescribed($code, $description)
            ? preg_match('/\b(?:bad|wrong|incorrect|invalid) addr(?:ess)?\b|\bno forwarding\b|\bundeliverable\b|\breturned mail\b|\bmoved\b/i', $description) === 1
            : in_array(strtoupper($code), ['BA', 'FA'], true);
    }

    /**
     * Whether a reason for no mail says only that the address is missing
     * or not complete.
     */
    public static function saysAddressIsMissing(string $code, string $description): bool
    {
        return self::isDescribed($code, $description)
            ? preg_match('/\b(?:no|missing|incomplete) (?:zip|addr(?:ess)?)\b/i', $description) === 1
            : strtoupper($code) === 'NZ';
    }

    /**
     * Whether a description says more than the code itself does.
     */
    private static function isDescribed(string $code, string $description): bool
    {
        return $description !== '' && strcasecmp($description, $code) !== 0;
    }

    /**
     * The kind of contact an activity was.
     */
    public static function contact(string $code, string $description): string
    {
        $words = $description === '' ? $code : $description;

        return match (1) {
            preg_match('/\be-?mail/i', $words) => 'email',
            preg_match('/\b(?:tele)?phone|\bcall(?:s|ed)?\b/i', $words) => 'call',
            preg_match('/\bmeeting\b|\bmet\b|\bvisit(?:s|ed)?\b|\bin person\b/i', $words) => 'meeting',
            default => 'note',
        };
    }
}
