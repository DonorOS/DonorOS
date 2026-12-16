<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Actions\Funds\ManageFundsAction;
use App\Enums\FundRestriction;
use App\Services\Imports\Data\ParsedRow;

/**
 * Reads one row of a fund file: its name, the codes it goes by, whether
 * what is given to it is restricted, and whether it is still in use.
 */
final class FundRowInterpreter
{
    private const int LEGACY_ID_LIMIT = 255;

    public function __construct(
        private readonly ImportValueParser $parser,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field. Blank is an empty string.
     */
    public function interpret(array $fields): ParsedRow
    {
        $issues = [];
        $field = fn (string $key): ?string => ($fields[$key] ?? '') === '' ? null : $fields[$key];

        $name = $field('name');

        if ($name === null) {
            $issues[] = 'This row has no name.';
        }

        foreach ([
            ['name', 'The name', ManageFundsAction::NAME_LIMIT],
            ['code', 'The code', ManageFundsAction::CODE_LIMIT],
            ['gl_code', 'The GL code', ManageFundsAction::GL_CODE_LIMIT],
            ['legacy_id', 'The legacy ID', self::LEGACY_ID_LIMIT],
        ] as [$key, $label, $limit]) {
            if (mb_strlen((string) $field($key)) > $limit) {
                $issues[] = "{$label} can be at most {$limit} characters.";
            }
        }

        return new ParsedRow([
            'legacy_id' => $field('legacy_id'),
            'name' => $name === null ? null : trim((string) preg_replace('/\s+/', ' ', $name)),
            'code' => $field('code'),
            'gl_code' => $field('gl_code'),
            'restriction' => $this->restriction($field('restriction'), $issues)->value,
            'description' => $field('description'),
            'archived' => $this->parser->archived($field('archived'), $field('active'), $issues),
        ], $issues);
    }

    /**
     * @param  list<string>  $issues
     */
    private function restriction(?string $value, array &$issues): FundRestriction
    {
        if ($value === null) {
            return FundRestriction::Unrestricted;
        }

        $key = $this->parser->key($value);

        // "Restricted: yes" and "Temporarily restricted" both say it is. "Unrestricted" holds the word too, so it is asked first.
        return match (true) {
            str_contains($key, 'unrestricted'), in_array($key, ['general', 'operating', 'none'], true), $this->parser->boolean($value) === false => FundRestriction::Unrestricted,
            str_contains($key, 'restricted'), str_contains($key, 'endow'), $this->parser->boolean($value) === true => FundRestriction::Restricted,
            default => $this->unknown($value, $issues),
        };
    }

    /**
     * @param  list<string>  $issues
     */
    private function unknown(string $value, array &$issues): FundRestriction
    {
        $issues[] = "\"{$value}\" does not say whether the fund is restricted. Use restricted or unrestricted.";

        return FundRestriction::Unrestricted;
    }
}
