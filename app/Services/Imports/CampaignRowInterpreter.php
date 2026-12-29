<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Actions\Campaigns\ManageCampaignsAction;
use App\Models\ImportRun;
use App\Services\Imports\Data\ParsedRow;
use App\Services\Organization\OrganizationSettingsService;

/**
 * Reads one row of a campaign file: its name and code, the campaign it is
 * part of, when it runs, what it sets out to raise, and whether it is still
 * in use. The campaign it is part of is found afterwards.
 */
final class CampaignRowInterpreter
{
    private const int LEGACY_ID_LIMIT = 255;

    public function __construct(
        private readonly ImportValueParser $parser,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field. Blank is an empty string.
     */
    public function interpret(array $fields, ImportRun $run): ParsedRow
    {
        $issues = [];
        $field = fn (string $key): ?string => ($fields[$key] ?? '') === '' ? null : $fields[$key];

        $name = $field('name');

        if ($name === null) {
            $issues[] = 'This row has no name.';
        }

        foreach ([
            ['name', 'The name', ManageCampaignsAction::NAME_LIMIT],
            ['code', 'The code', ManageCampaignsAction::CODE_LIMIT],
            ['legacy_id', 'The legacy ID', self::LEGACY_ID_LIMIT],
            ['parent_legacy_id', 'The legacy ID of the campaign it is part of', self::LEGACY_ID_LIMIT],
        ] as [$key, $label, $limit]) {
            if (mb_strlen((string) $field($key)) > $limit) {
                $issues[] = "{$label} can be at most {$limit} characters.";
            }
        }

        $startsOn = $this->date($field('starts_on'), 'start', $run, $issues);
        $endsOn = $this->date($field('ends_on'), 'end', $run, $issues);

        if ($startsOn !== null && $endsOn !== null && $endsOn < $startsOn) {
            $issues[] = 'The campaign ends before it starts.';
        }

        return new ParsedRow([
            'legacy_id' => $field('legacy_id'),
            'name' => $name === null ? null : trim((string) preg_replace('/\s+/', ' ', $name)),
            'code' => $field('code'),
            'parent_legacy_id' => $field('parent_legacy_id'),
            'parent' => $field('parent'),
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'goal_cents' => $this->goal($field('goal'), $issues),
            'description' => $field('description'),
            'archived' => $this->parser->archived($field('archived'), $field('active'), $issues),
        ], $issues);
    }

    /**
     * @param  list<string>  $issues
     */
    private function date(?string $value, string $which, ImportRun $run, array &$issues): ?string
    {
        if ($value === null) {
            return null;
        }

        $date = $this->parser->date($value, $run->dateOrder());

        if ($date === null) {
            $issues[] = "\"{$value}\" is not a {$which} date DonorOS can read. Write it as 3/15/2024 or 2024-03-15.";
        }

        return $date;
    }

    /**
     * A campaign with no goal has none. A goal of nothing is read as none
     * too: a system that has no goal for a campaign often writes zero. A
     * campaign takes the organization's currency, so a goal that names
     * another, by a code or a sign, is an issue: nothing is converted.
     *
     * @param  list<string>  $issues
     */
    private function goal(?string $value, array &$issues): ?int
    {
        if ($value === null) {
            return null;
        }

        $cents = $this->parser->money($value);

        if ($cents === null || $cents < 0) {
            $issues[] = "\"{$value}\" is not a goal. Write an amount, or leave it blank.";

            return null;
        }

        $organizationCurrency = $this->settings->currency();
        $other = $this->parser->otherCurrencyBeside($value, $organizationCurrency);

        if ($other !== null) {
            $issues[] = "\"{$value}\" is in {$other}, and DonorOS records your campaigns in {$organizationCurrency}. An import converts no amount.";

            return null;
        }

        return $cents === 0 ? null : $cents;
    }
}
