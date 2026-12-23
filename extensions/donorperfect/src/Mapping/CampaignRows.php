<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Mapping;

use App\Contracts\Imports\Data\SourcePage;

/**
 * DonorPerfect's campaigns and solicitations as campaigns.
 *
 * A DonorPerfect gift names a campaign and a solicitation, either of which
 * may be blank, and DonorPerfect does not say that a solicitation belongs
 * to a campaign. A DonorOS gift names one campaign, which may be part of a
 * larger one. So a solicitation becomes a campaign within each campaign its
 * gifts name, and one of its own for gifts that name none. A gift goes to
 * its solicitation there, and counts toward its campaign as well.
 *
 * Where a campaign is chosen, only its name is shown, so each has a name
 * of its own. A campaign keeps the name it has in DonorPerfect, and a
 * solicitation whose name another would share says which it is.
 */
final class CampaignRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'parent_legacy_id', 'starts_on', 'ends_on', 'goal', 'active'];

    /**
     * The ID of the campaign a gift goes to. It is blank for a gift that
     * names neither a campaign nor a solicitation. DonorPerfect takes a
     * code for the same one whatever its case.
     */
    public static function id(string $campaign, string $solicitation): string
    {
        [$campaign, $solicitation] = [mb_strtoupper(Codes::named($campaign)), mb_strtoupper(Codes::named($solicitation))];

        return match (true) {
            $campaign === '' && $solicitation === '' => '',
            $solicitation === '' => "C-{$campaign}",
            $campaign === '' => "S-{$solicitation}",
            default => "C-{$campaign}/S-{$solicitation}",
        };
    }

    /**
     * @param  list<Record>  $campaigns  The codes of CAMPAIGN.
     * @param  list<Record>  $solicitations  The codes of SOLICIT_CODE.
     * @param  list<array{campaign: string, solicitation: string}>  $pairs  What gifts name together.
     */
    public function page(array $campaigns, array $solicitations, array $pairs): SourcePage
    {
        $pairs = array_map(fn (array $pair): array => ['campaign' => Codes::named($pair['campaign']), 'solicitation' => Codes::named($pair['solicitation'])], $pairs);
        [$campaignsByCode, $solicitationsByCode] = [$this->byCode($campaigns, $pairs, 'campaign'), $this->byCode($solicitations, $pairs, 'solicitation')];
        $within = [];
        $rows = [];

        foreach ($pairs as $pair) {
            if ($pair['solicitation'] !== '') {
                $within[mb_strtoupper($pair['solicitation'])][mb_strtoupper($pair['campaign'])] = $pair['campaign'];
            }
        }

        $campaignNames = array_map(fn (array $campaign): string => $campaign[1], $campaignsByCode);
        $taken = array_fill_keys(array_map(Names::compared(...), $campaignNames), true);

        // The campaigns first, as a solicitation's row names the one it is part of.
        foreach ($campaignsByCode as [$record, $name]) {
            $rows[] = $this->row(self::id($record->text('code'), ''), $name, '', $record);
        }

        foreach ($solicitationsByCode as $code => [$record, $name]) {
            // One that no gift names yet stands by itself.
            $used = $within[$code] ?? [''];
            sort($used, SORT_STRING);

            $isTaken = isset($taken[Names::compared($name)]);

            foreach ($used as $campaign) {
                $called = $this->solicitationName($name, $campaignNames[mb_strtoupper($campaign)] ?? '', $isTaken, count($used) > 1);
                $row = $this->row(self::id($campaign, $record->text('code')), $called, self::id($campaign, ''), $record);

                // A goal set once is not multiplied by the campaigns it was shared with.
                $rows[] = count($used) > 1 ? [...$row, 'goal' => ''] : $row;
            }
        }

        return new SourcePage($rows, null, count($rows));
    }

    /**
     * What a solicitation is called in one of the places it is used.
     *
     * @param  string  $campaign  The name of the campaign it is within there, or blank.
     * @param  bool  $isTaken  Whether a campaign has the solicitation's name.
     * @param  bool  $isElsewhere  Whether the solicitation is used in another place too.
     */
    private function solicitationName(string $name, string $campaign, bool $isTaken, bool $isElsewhere): string
    {
        return match (true) {
            $campaign === '' => $isTaken ? Names::apart($name, 'solicitation, no campaign') : $name,
            ! $isTaken && ! $isElsewhere => $name,
            Names::compared($campaign) === Names::compared($name) => Names::apart($name, 'solicitation'),
            default => Names::apart($name, $campaign),
        };
    }

    /**
     * Each code with the name it goes by, by the code. A code that a gift
     * names and that is on no list goes by itself.
     *
     * @param  list<Record>  $codes
     * @param  list<array{campaign: string, solicitation: string}>  $pairs
     * @param  'campaign'|'solicitation'  $side
     * @return array<string, array{0: Record, 1: string}>
     */
    private function byCode(array $codes, array $pairs, string $side): array
    {
        $listed = [];

        foreach ($codes as $code) {
            if (Codes::named($code->text('code')) !== '') {
                $listed[mb_strtoupper($code->text('code'))] = $code;
            }
        }

        foreach ($pairs as $pair) {
            if ($pair[$side] !== '') {
                $listed[mb_strtoupper($pair[$side])] ??= new Record(['code' => $pair[$side]]);
            }
        }

        $records = array_values($listed);

        return array_combine(
            array_map(strval(...), array_keys($listed)),
            array_map(fn (Record $record, string $name): array => [$record, $name], $records, Names::of($records)),
        );
    }

    /**
     * @return array<string, string>
     */
    private function row(string $id, string $name, string $parent, Record $code): array
    {
        $goal = $code->amount('goal');

        return [
            'legacy_id' => $id,
            'name' => $name,
            'parent_legacy_id' => $parent,
            'starts_on' => $code->date('start_date'),
            'ends_on' => $code->date('end_date'),
            // A goal of nothing is no goal.
            'goal' => $goal === '0.00' ? '' : $goal,
            'active' => $code->text('inactive') === '' ? '' : ($code->isYes('inactive') ? 'no' : 'yes'),
        ];
    }
}
