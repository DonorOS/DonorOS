<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Mapping;

/**
 * A Givebutter fund as a fund.
 */
final class FundRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'code'];

    public const string WITHOUT_ID = 'funds with no ID, which no transaction can name';

    /**
     * The longest code DonorOS keeps. Givebutter's may be longer. A gift
     * names its fund by ID, so one is left off and never cut short.
     */
    public const int LONGEST_CODE = 32;

    public function map(Record $fund): Mapped
    {
        // The reference says a fund's ID may be null.
        if ($fund->id('id') === '') {
            return Mapped::leftOut(self::WITHOUT_ID);
        }

        return new Mapped([[
            'legacy_id' => $fund->id('id'),
            'name' => $fund->text('name'),
            'code' => self::code($fund),
        ]]);
    }

    /**
     * The code of a fund or a campaign, when DonorOS can keep it.
     */
    public static function code(Record $record): string
    {
        $code = $record->text('code');

        return mb_strlen($code) > self::LONGEST_CODE ? '' : $code;
    }
}
