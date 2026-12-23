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

    /**
     * @param  list<Record>  $codes
     * @return list<string>
     */
    public static function of(array $codes): array
    {
        $names = array_map(fn (Record $code): string => $code->text('description') !== '' ? $code->text('description') : $code->text('code'), $codes);
        $uses = array_count_values(array_map(self::compared(...), $names));

        return array_map(
            fn (Record $code, string $name): string => mb_substr($uses[self::compared($name)] > 1 && $name !== $code->text('code') ? "{$name} ({$code->text('code')})" : $name, 0, self::LIMIT),
            $codes,
            $names,
        );
    }

    private static function compared(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
