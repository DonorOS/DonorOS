<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Mapping;

use App\Services\Money\MoneyService;

/**
 * A line of DonorPerfect's gift table as a gift row.
 *
 * DonorPerfect keeps gifts, pledges, soft credits, and the history of its
 * corrections in one table, and tells them apart by a letter. A line that
 * is a gift, G, is money given, at the amount it stands at after any
 * adjustment. Every other kind is left out: adding one up beside the gifts
 * would count money twice, or count a promise as money.
 *
 * The parts of a split gift share the ID of the main gift they are linked
 * to, and DonorOS records them as one gift split between funds.
 *
 * To adjust a gift, DonorPerfect marks its line A, adds a line H for the
 * difference, and adds a new gift, with a new ID, that is linked to the
 * first by ALINK. The new one comes over under the ID the gift had at
 * first, so that a gift adjusted between two migrations is found on file
 * and not recorded a second time.
 */
final readonly class GiftRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_gift_id', 'constituent_legacy_id', 'amount', 'currency', 'gift_date', 'payment_method', 'check_number', 'fund_legacy_id',
        'campaign_legacy_id', 'memo', 'asset_description', 'fair_market_value', 'acknowledged', 'anonymous', 'soft_credit_legacy_id',
        'soft_credit_amount',
    ];

    public const string PLEDGES = 'pledges';

    public const string NOTHING_GIVEN = 'gifts of $0.00';

    public const string FURTHER_SOFT_CREDITS = 'soft credits DonorOS has no place for';

    public const string OTHER_LINES = 'lines of a kind DonorOS does not know';

    /**
     * What each kind of line is called where it is counted. A main gift, M,
     * and a soft credit, S, are not here: they come over with the gifts
     * they belong to, and only a soft credit with no place is counted.
     */
    private const array LEFT_OUT = [
        'P' => self::PLEDGES,
        'A' => 'earlier amounts of adjusted gifts',
        'H' => 'adjustments, already in the gifts\' amounts',
        'C' => 'voided gifts',
        'J' => 'voided gifts',
        'N' => 'notifications',
        'R' => 'failed payments',
        'Y' => 'pending payments',
    ];

    private const int CHECK_NUMBER_LIMIT = 32;

    public function __construct(private MoneyService $money) {}

    /**
     * The main gift a line is a part of, or null when it is a gift of its own.
     */
    public static function mainGiftOf(Record $gift): ?string
    {
        return $gift->text('record_type') === 'G' && $gift->isYes('split_gift') && $gift->id('glink') !== '' ? $gift->id('glink') : null;
    }

    /**
     * @param  array<string, list<Record>>  $softCredits  The soft credits of the page's gifts, by the gift each is linked to.
     * @param  array<string, Record>  $named  The gifts that the page's lines name, by their IDs.
     * @param  array<string, string>  $giftTypes  What each GIFT_TYPE code means, by the code in capitals.
     * @param  array<string, string>  $firstIds  The ID each adjusted gift had at first, by the ID it has now.
     */
    public function map(Record $gift, array $softCredits = [], array $named = [], array $giftTypes = [], array $firstIds = []): Mapped
    {
        $kind = $gift->text('record_type');

        if ($kind === 'M') {
            // What its parts could not carry is counted here, once.
            return new Mapped([], $this->counted($this->placed($gift, $softCredits, isWhole: true)[1]));
        }

        if ($kind === 'S') {
            $credited = $named[$gift->id('glink')] ?? null;

            return new Mapped([], $this->counted(in_array($credited?->text('record_type'), ['G', 'M'], true) ? 0 : 1));
        }

        if ($kind !== 'G') {
            return Mapped::leftOut(self::LEFT_OUT[$kind] ?? self::OTHER_LINES);
        }

        $id = self::mainGiftOf($gift) ?? $gift->id('gift_id');
        $amount = $gift->amount('amount');

        if ($amount === '0.00') {
            return Mapped::leftOut(self::NOTHING_GIVEN);
        }

        $type = $gift->text('gift_type');
        $meaning = $gift->text('gift_type_descr') !== '' ? $gift->text('gift_type_descr') : ($giftTypes[mb_strtoupper($type)] ?? '');
        $method = Codes::paymentMethod($type, $meaning);
        $narrative = $gift->text('gift_narrative');
        $reference = $method === 'check' ? $gift->text('reference') : '';
        $isLong = mb_strlen($reference) > self::CHECK_NUMBER_LIMIT;
        [$credit, $noPlace] = $this->placed($gift, $softCredits);
        $mainGift = $named[self::mainGiftOf($gift) ?? ''] ?? null;
        $forAll = $mainGift === null ? null : $this->placed($mainGift, $softCredits, isWhole: true)[0];

        if ($credit !== null && $forAll !== null) {
            // The credit for all of the gift is carried by every part, and leaves no place for this one.
            [$credit, $noPlace] = [null, $noPlace + 1];
        }

        return new Mapped([[
            'legacy_gift_id' => $firstIds[$id] ?? $id,
            'constituent_legacy_id' => $gift->id('donor_id'),
            'amount' => $amount,
            'currency' => preg_match('/^[A-Za-z]{3}$/', $gift->text('currency')) === 1 ? $gift->text('currency') : '',
            'gift_date' => $gift->date('gift_date'),
            'payment_method' => $method,
            'check_number' => $isLong ? '' : $reference,
            'fund_legacy_id' => FundRows::id($gift->text('gl_code')),
            'campaign_legacy_id' => CampaignRows::id($gift->text('campaign'), $gift->text('solicit_code')),
            'memo' => trim($narrative.($isLong ? "\nReference: {$reference}" : '')),
            'asset_description' => in_array($method, ['stock', 'in_kind'], true) ? $this->firstOf($narrative, $meaning, 'Given in kind') : '',
            'fair_market_value' => $this->benefit($gift, $amount, $method),
            'acknowledged' => $gift->text('rcpt_date') !== '' ? 'yes' : '',
            'anonymous' => $gift->isYes('anongift') ? 'yes' : '',
            // A credit for all of a split gift goes on each of its parts, for the part's own amount.
            'soft_credit_legacy_id' => ($forAll ?? $credit)?->id('donor_id') ?? '',
            'soft_credit_amount' => $credit?->amount('amount') ?? '',
        ]], $this->counted($noPlace));
    }

    /**
     * The soft credit a gift carries, and how many it has no place for. A
     * gift carries one, to someone other than its donor, for no more than
     * its amount. A split gift carries one for the whole of it: which part a
     * smaller one belongs to is not said.
     *
     * @param  array<string, list<Record>>  $softCredits
     * @return array{0: Record|null, 1: int}
     */
    private function placed(Record $gift, array $softCredits, bool $isWhole = false): array
    {
        $linked = $softCredits[$gift->id('gift_id')] ?? [];
        [$given, $donor] = [$this->cents($gift->amount('amount')), $gift->id('donor_id')];

        $taken = array_find($linked, function (Record $credit) use ($given, $donor, $isWhole): bool {
            $credited = $this->cents($credit->amount('amount'));

            return $credit->id('donor_id') !== '' && $credit->id('donor_id') !== $donor && $credited > 0 && ($isWhole ? $credited === $given : $credited <= $given);
        });

        return [$taken, count($linked) - ($taken === null ? 0 : 1)];
    }

    /**
     * @return array<string, int>
     */
    private function counted(int $softCredits): array
    {
        return $softCredits === 0 ? [] : [self::FURTHER_SOFT_CREDITS => $softCredits];
    }

    /**
     * The value of what the donor received. On a gift of stock or in kind,
     * a value of the whole gift or more is what was given was worth, and
     * not something the donor received.
     */
    private function benefit(Record $gift, string $amount, string $method): string
    {
        $value = $gift->amount('fmv');
        $isOfTheGiftItself = in_array($method, ['stock', 'in_kind'], true) && $this->cents($value) >= $this->cents($amount);

        return $value === '0.00' || $isOfTheGiftItself ? '' : $value;
    }

    private function cents(string $amount): int
    {
        return $this->money->isValid($amount) ? $this->money->toCents($amount) : 0;
    }

    private function firstOf(string ...$values): string
    {
        return array_find($values, fn (string $value): bool => $value !== '') ?? '';
    }
}
