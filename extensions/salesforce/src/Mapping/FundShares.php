<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * What part of an amount each fund was given, from NPSP's allocations.
 *
 * An allocation gives a fund an amount, or a percentage of the whole. The
 * percentages are shared out together, by the largest remainder, so that
 * they come to what they come to and not to a cent more. What no
 * allocation covers belongs to no fund, and is kept under a blank ID.
 */
final readonly class FundShares
{
    /**
     * @var list<string>
     */
    public const array COLUMNS = ['Id', 'npsp__General_Accounting_Unit__c', 'npsp__Opportunity__c', 'npsp__Payment__c', 'npsp__Amount__c', 'npsp__Percent__c'];

    /**
     * What is kept under no fund.
     */
    public const string NONE = '';

    public function __construct(private Amounts $amounts) {}

    /**
     * Each fund's part of the whole, in cents, by the fund's ID, and last
     * the part of no fund. The parts add up to the whole.
     *
     * Null when the allocations cannot be right: they come to more than the
     * whole, or one cannot be read.
     *
     * @param  list<Record>  $allocations
     * @return array<string, int>|null
     */
    public function of(int $wholeCents, array $allocations): ?array
    {
        $given = [];
        $percents = [];

        foreach ($allocations as $index => $allocation) {
            $percent = $allocation->text('npsp__Percent__c');
            $given[$index] = 0;

            // An allocation by percentage is that percentage of the whole, whatever amount NPSP last worked out for it.
            if ($percent !== '' && trim($percent, '0.') !== '') {
                $percents[$index] = $this->amounts->percent($percent);
            } elseif ($allocation->text('npsp__Amount__c') !== '') {
                $given[$index] = $this->amounts->cents($allocation->text('npsp__Amount__c'));
            }
        }

        if (in_array(null, $given, true) || in_array(null, $percents, true) || array_any($given, fn (int $cents): bool => $cents < 0)) {
            return null;
        }

        $left = $wholeCents - array_sum($given);
        $percent = array_sum($percents);

        if ($left < 0 || $percent > Amounts::WHOLE) {
            return null;
        }

        [$byPercent, $remainder] = Shares::portion($wholeCents, $percent, Amounts::WHOLE);

        if ($byPercent > $left) {
            return null;
        }

        // Half a cent or more is a cent, unless it is spoken for.
        $byPercent = min($left, $byPercent + ($remainder * 2 >= Amounts::WHOLE ? 1 : 0));

        foreach (array_combine(array_keys($percents), Shares::of($byPercent, array_values($percents))) as $index => $cents) {
            $given[$index] = $cents;
        }

        $funds = [];

        foreach ($allocations as $index => $allocation) {
            $fund = $allocation->id('npsp__General_Accounting_Unit__c');

            if ($fund !== '' && $given[$index] > 0) {
                $funds[$fund] = ($funds[$fund] ?? 0) + $given[$index];
            }
        }

        return [...$funds, self::NONE => $wholeCents - array_sum($funds)];
    }

    /**
     * Take a payment out of what is left of each fund's part, and give what
     * it takes from each.
     *
     * A payment is shared among the funds in proportion to what is left of
     * each part, by the largest remainder, in whole cents. Taken in turn,
     * the payments of a donation paid in full come to each fund's part
     * exactly. Whatever a payment is beyond the donation goes to no fund.
     *
     * @param  array<string, int>  $left  What is left of each fund's part, which this takes from.
     * @return array<string, int>
     */
    public function take(int $paymentCents, array &$left): array
    {
        $covered = min($paymentCents, array_sum($left));
        $taken = array_combine(array_keys($left), Shares::of($covered, array_values($left)));

        foreach ($taken as $fund => $cents) {
            $left[$fund] -= $cents;
        }

        $taken[self::NONE] = ($taken[self::NONE] ?? 0) + $paymentCents - $covered;

        return $taken;
    }
}
