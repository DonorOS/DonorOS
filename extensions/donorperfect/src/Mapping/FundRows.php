<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Mapping;

use App\Contracts\Imports\Data\SourcePage;

/**
 * DonorPerfect's General Ledger codes as funds. A fund goes by its code's
 * description, and keeps the code.
 */
final class FundRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'code', 'gl_code', 'active'];

    private const int CODE_LIMIT = 32;

    private const int GL_CODE_LIMIT = 64;

    /**
     * The ID a fund keeps. DonorPerfect takes a code for the same one
     * whatever its case, so a gift may write it either way.
     */
    public static function id(string $code): string
    {
        return mb_strtoupper(Codes::named($code));
    }

    /**
     * @param  list<Record>  $codes
     */
    public function page(array $codes): SourcePage
    {
        $codes = array_values(array_filter($codes, fn (Record $code): bool => self::id($code->text('code')) !== ''));
        $names = Names::of($codes);

        return new SourcePage(array_map(fn (Record $code, string $name): array => [
            'legacy_id' => self::id($code->text('code')),
            'name' => $name,
            'code' => mb_strlen($code->text('code')) <= self::CODE_LIMIT ? $code->text('code') : '',
            'gl_code' => mb_strlen($code->text('code')) <= self::GL_CODE_LIMIT ? $code->text('code') : '',
            'active' => $code->text('inactive') === '' ? '' : ($code->isYes('inactive') ? 'no' : 'yes'),
        ], $codes, $names), null, count($codes));
    }
}
