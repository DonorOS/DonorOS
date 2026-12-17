<?php

declare(strict_types=1);

namespace App\Services\Json;

use JsonException;

/**
 * Reads JSON with every number kept as the exact decimal text it was
 * written as. PHP's own decoder turns `1250.10` into a float, which cannot
 * hold an amount: this gives the string `1250.10`.
 *
 * An exponent is applied by moving the decimal point, never by arithmetic:
 * `1.5E3` is `1500`, and `-2.5e-1` is `-0.25`. Every other value is read as
 * `json_decode()` reads it, with objects as arrays.
 */
final class ExactJsonReader
{
    /**
     * A string, which is passed over whole, or a number, which is turned
     * into a string. A string is matched first wherever one begins, so a
     * number inside one is never touched.
     */
    private const string TOKENS = '/"(?:[^"\\\\]++|\\\\.)*+"|-?(?:0|[1-9][0-9]*+)(?:\.[0-9]++)?(?:[eE][+-]?[0-9]++)?/';

    /**
     * The furthest an exponent may move the decimal point. Past it a number
     * is longer than any value DonorOS reads.
     */
    private const int LONGEST_SHIFT = 1000;

    /**
     * @throws JsonException When the text is not JSON, or holds a number too long to write out.
     */
    public function read(string $json): mixed
    {
        $quoted = preg_replace_callback(
            self::TOKENS,
            fn (array $match): string => $match[0][0] === '"' ? $match[0] : '"'.$this->plain($match[0]).'"',
            $json,
        );

        if ($quoted === null) {
            throw new JsonException('The text could not be read as JSON.');
        }

        return json_decode($quoted, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * A JSON number as plain decimal text. One written without an exponent
     * is given as it was written.
     *
     * @throws JsonException
     */
    private function plain(string $number): string
    {
        if (preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/', $number, $parts) !== 1) {
            throw new JsonException("[{$number}] is not a JSON number.");
        }

        if (($parts[4] ?? '') === '') {
            return $number;
        }

        [, $sign, $whole, $fraction] = $parts;
        $exponent = ltrim($parts[4], '+');

        // Compared as text first, so that an exponent too long for an integer is refused and never wraps.
        if (strlen(ltrim($exponent, '-0')) > 4 || abs((int) $exponent) > self::LONGEST_SHIFT) {
            throw new JsonException("[{$number}] is too long to write out.");
        }

        $digits = $whole.$fraction;
        $point = strlen($whole) + (int) $exponent;

        [$before, $after] = match (true) {
            $point <= 0 => ['0', str_repeat('0', -$point).$digits],
            $point >= strlen($digits) => [$digits.str_repeat('0', $point - strlen($digits)), ''],
            default => [substr($digits, 0, $point), substr($digits, $point)],
        };

        $before = ltrim($before, '0');

        return $sign.($before === '' ? '0' : $before).($after === '' ? '' : '.'.$after);
    }
}
