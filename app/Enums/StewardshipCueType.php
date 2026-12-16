<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A group of donors worth getting in touch with now. A cue is a live count
 * with the list behind it. It is stored nowhere, and creates no task.
 */
enum StewardshipCueType: string implements HasLabel
{
    case FirstTimeDonors = 'first-time-donors';
    case LapsedDonors = 'lapsed-donors';
    case RecurringAttention = 'recurring-attention';

    public function getLabel(): string
    {
        return match ($this) {
            self::FirstTimeDonors => 'First-time donors not yet receipted',
            self::LapsedDonors => 'Gave last year, not yet this year',
            self::RecurringAttention => 'Recurring gifts that failed or are past due',
        };
    }

    /**
     * The cue as a sentence, for the number it concerns.
     */
    public function sentence(int $count): string
    {
        $number = number_format($count);
        $one = $count === 1;

        return match ($this) {
            self::FirstTimeDonors => $one
                ? '1 first-time donor from the last twelve months is not yet receipted'
                : "{$number} first-time donors from the last twelve months are not yet receipted",
            self::LapsedDonors => $one
                ? '1 donor gave last fiscal year and has not yet given this year'
                : "{$number} donors gave last fiscal year and have not yet given this year",
            self::RecurringAttention => $one
                ? '1 recurring gift failed or is past due'
                : "{$number} recurring gifts failed or are past due",
        };
    }

    /**
     * Who the cue lists.
     */
    public function who(): string
    {
        return match ($this) {
            self::FirstTimeDonors => 'Their first gift came in the last twelve months and no receipt lists it yet.',
            self::LapsedDonors => 'They gave in the last fiscal year and have given nothing in this one.',
            self::RecurringAttention => 'The last charge of each did not go through.',
        };
    }

    /**
     * What takes someone off the list.
     */
    public function clearedBy(): string
    {
        return match ($this) {
            self::FirstTimeDonors => 'A receipt or a year-end statement that lists the gift takes them off this list. A call or a note does not.',
            self::LapsedDonors => 'Their next gift takes them off this list.',
            self::RecurringAttention => 'A charge that succeeds, or canceling the plan, takes it off this list.',
        };
    }

    /**
     * Who the cue lists, and what takes someone off the list.
     */
    public function explanation(): string
    {
        return $this->who().' '.$this->clearedBy();
    }
}
