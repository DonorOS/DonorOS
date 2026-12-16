<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Services;

/**
 * Why a charge failed, in a few words of DonorOS's own.
 *
 * Authorize.net gives a response reason code and a sentence of its own.
 * Only the code is read: a code that is known becomes a phrase written
 * here, and any other the general one. Authorize.net's sentence is never
 * kept or shown.
 */
final class FailureReasons
{
    public const string GENERAL = 'The charge did not go through';

    private const string DECLINED = 'The card was declined';

    private const string EXPIRED = 'The card has expired';

    private const string NOT_ACCEPTED = 'The card details were not accepted';

    private const string KIND_NOT_TAKEN = 'This kind of card is not accepted';

    private const string BANK_ERROR = 'The bank could not process the payment';

    /**
     * Response reason codes, as Authorize.net's reference lists them.
     */
    private const array PHRASES = [
        '2' => self::DECLINED,
        '3' => self::DECLINED,
        '4' => self::DECLINED,
        '6' => self::NOT_ACCEPTED,
        '7' => self::NOT_ACCEPTED,
        '8' => self::EXPIRED,
        '17' => self::KIND_NOT_TAKEN,
        '19' => self::BANK_ERROR,
        '20' => self::BANK_ERROR,
        '27' => self::NOT_ACCEPTED,
        '28' => self::KIND_NOT_TAKEN,
        '37' => self::NOT_ACCEPTED,
        '41' => self::DECLINED,
        '44' => self::DECLINED,
        '45' => self::DECLINED,
        '57' => self::BANK_ERROR,
        '63' => self::BANK_ERROR,
        '65' => self::DECLINED,
        '78' => self::NOT_ACCEPTED,
        '127' => self::NOT_ACCEPTED,
        '141' => self::DECLINED,
        '145' => self::DECLINED,
        '165' => self::DECLINED,
        '191' => self::DECLINED,
        '200' => self::DECLINED,
        '201' => self::DECLINED,
        '202' => self::DECLINED,
        '203' => self::DECLINED,
        '204' => self::DECLINED,
        '205' => self::DECLINED,
        '250' => self::DECLINED,
        '251' => self::DECLINED,
        '254' => self::DECLINED,
        '315' => self::NOT_ACCEPTED,
        '316' => self::NOT_ACCEPTED,
        '317' => self::EXPIRED,
    ];

    public function for(?string $reasonCode): string
    {
        return self::PHRASES[$reasonCode ?? ''] ?? self::GENERAL;
    }
}
