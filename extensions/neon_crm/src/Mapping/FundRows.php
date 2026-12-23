<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

/**
 * A Neon CRM fund as a fund. A purpose, which narrows a fund, is not one:
 * it is kept in a gift's memo.
 */
final class FundRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'code', 'active'];

    public const string LONG_CODES = 'fund and campaign codes longer than DonorOS keeps';

    /**
     * The longest code DonorOS keeps.
     */
    private const int LONGEST_CODE = 32;

    public function map(Record $fund): Mapped
    {
        [$code, $leftOut] = self::code($fund);

        return new Mapped([[
            'legacy_id' => $fund->text('id'),
            'name' => $fund->text('name'),
            'code' => $code,
            'active' => self::active($fund),
        ]], $leftOut);
    }

    /**
     * A record's code, and what is left out when it is too long to keep.
     *
     * @return array{0: string, 1: array<string, int>}
     */
    public static function code(Record $record): array
    {
        $code = $record->text('code');

        return mb_strlen($code) > self::LONGEST_CODE ? ['', [self::LONG_CODES => 1]] : [$code, []];
    }

    public static function active(Record $record): string
    {
        return match (strtoupper($record->text('status'))) {
            'ACTIVE' => 'yes',
            'INACTIVE', 'DELETED' => 'no',
            default => '',
        };
    }
}
