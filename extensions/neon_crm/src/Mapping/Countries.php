<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

use Locale;

/**
 * The two-letter code of a country Neon CRM gives by its name in English.
 */
final class Countries
{
    /**
     * Names in use beside the ones the locale data gives.
     */
    private const array ALSO = [
        'unitedstatesofamerica' => 'US', 'usa' => 'US', 'us' => 'US', 'unitedkingdom' => 'GB', 'uk' => 'GB', 'greatbritain' => 'GB',
        'england' => 'GB', 'scotland' => 'GB', 'wales' => 'GB', 'northernireland' => 'GB', 'serbia' => 'RS', 'russia' => 'RU',
        'russianfederation' => 'RU', 'turkey' => 'TR', 'czechrepublic' => 'CZ', 'korearepublicof' => 'KR', 'republicofkorea' => 'KR',
        'vietnam' => 'VN', 'ivorycoast' => 'CI', 'cotedivoire' => 'CI', 'hongkong' => 'HK', 'macau' => 'MO', 'myanmar' => 'MM', 'burma' => 'MM',
        'swaziland' => 'SZ', 'macedonia' => 'MK', 'capeverde' => 'CV', 'bahamasthe' => 'BS', 'thebahamas' => 'BS', 'gambiathe' => 'GM',
        'virginislandsus' => 'VI', 'virginislandsbritish' => 'VG', 'palestine' => 'PS', 'moldovarepublicof' => 'MD', 'iranislamicrepublicof' => 'IR',
        'taiwanprovinceofchina' => 'TW', 'tanzaniaunitedrepublicof' => 'TZ', 'venezuelabolivarianrepublicof' => 'VE',
    ];

    /**
     * Codes the locale data names that are no country's, or no longer one's.
     */
    private const array NOT_COUNTRIES = [
        'AN', 'BU', 'CS', 'DD', 'DY', 'EU', 'EZ', 'FX', 'HV', 'NH', 'NT', 'QO', 'RH', 'SU', 'TP', 'UK', 'UN', 'VD', 'XA', 'XB', 'YD', 'YU', 'ZR', 'ZZ',
    ];

    /**
     * @var array<string, string>|null
     */
    private static ?array $codes = null;

    /**
     * The code, or null when no country goes by the name.
     */
    public static function code(string $name): ?string
    {
        $name = trim($name);

        if (preg_match('/^[A-Za-z]{2}$/', $name) === 1) {
            return self::ALSO[strtolower($name)] ?? strtoupper($name);
        }

        return self::ALSO[self::key($name)] ?? self::codes()[self::key($name)] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private static function codes(): array
    {
        if (self::$codes !== null) {
            return self::$codes;
        }

        $codes = [];

        foreach (range('A', 'Z') as $first) {
            foreach (range('A', 'Z') as $second) {
                $code = $first.$second;
                $name = in_array($code, self::NOT_COUNTRIES, true) ? '' : (string) Locale::getDisplayRegion("-{$code}", 'en');

                // A code that is no region's is given back as it is.
                if ($name !== '' && $name !== $code) {
                    $codes[self::key($name)] ??= $code;
                }
            }
        }

        return self::$codes = $codes;
    }

    private static function key(string $name): string
    {
        return (string) preg_replace('/[^a-z]+/', '', mb_strtolower(strtr($name, ['&' => 'and', 'ç' => 'c', 'é' => 'e', 'ã' => 'a', 'í' => 'i', 'ô' => 'o', 'ü' => 'u', 'Å' => 'a', 'å' => 'a'])));
    }
}
