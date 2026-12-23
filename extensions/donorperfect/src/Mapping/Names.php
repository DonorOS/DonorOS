<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Mapping;

/**
 * The name each code goes by: its description, or the code when it has
 * none. Where two codes have one description, each name says its code.
 */
final class Names
{
    private const int LIMIT = 255;

    private const int DETAIL_LIMIT = 120;

    /**
     * @param  list<Record>  $codes
     * @return list<string>
     */
    public static function of(array $codes): array
    {
        $names = array_map(fn (Record $code): string => $code->text('description') !== '' ? $code->text('description') : $code->text('code'), $codes);
        $uses = array_count_values(array_map(self::compared(...), $names));

        return array_map(
            fn (Record $code, string $name): string => $uses[self::compared($name)] > 1 && $name !== $code->text('code') ? self::apart($name, $code->text('code')) : mb_substr($name, 0, self::LIMIT),
            $codes,
            $names,
        );
    }

    /**
     * A name with what tells it from another like it. A long name is cut
     * short before that is.
     */
    public static function apart(string $name, string $detail): string
    {
        $detail = ' ('.mb_substr($detail, 0, self::DETAIL_LIMIT).')';

        return mb_substr($name, 0, self::LIMIT - mb_strlen($detail)).$detail;
    }

    /**
     * What a name comes to when it is compared with another.
     */
    public static function compared(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
