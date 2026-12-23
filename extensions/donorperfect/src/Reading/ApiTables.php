<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Reading;

use DonorOS\DonorPerfect\Api\DonorPerfectApi;
use DonorOS\DonorPerfect\Mapping\Record;
use RuntimeException;

/**
 * DonorPerfect's tables over its API.
 *
 * Each organization has fields of its own, and keeps some of DonorPerfect's
 * in a second table, so a column is asked for only once one record has
 * shown that the table has it: a statement that names a missing column is
 * refused whole.
 */
final readonly class ApiTables implements Tables
{
    /**
     * The columns read from each table, where the table has them.
     *
     * @var array<string, list<string>>
     */
    private const array COLUMNS = [
        'donors' => [
            'donor_id', 'org_rec', 'title', 'first_name', 'middle_name', 'last_name', 'suffix', 'address', 'address2', 'city', 'state', 'zip', 'country',
            'email', 'home_phone', 'mobile_phone', 'business_phone', 'nomail', 'nomail_reason', 'no_email', 'nocall', 'deceased',
            'narrative', 'created_date', 'modified_date',
        ],
        'gifts' => [
            'gift_id', 'donor_id', 'record_type', 'amount', 'gift_date', 'gift_type', 'reference', 'gl_code', 'campaign', 'solicit_code', 'gift_narrative',
            'fmv', 'currency', 'split_gift', 'glink', 'alink', 'anongift', 'rcpt_date',
        ],
        'contacts' => [
            'contact_id', 'donor_id', 'activity_code', 'by_whom', 'contact_date', 'due_date', 'completed_date', 'comment',
        ],
    ];

    /**
     * Each kind's table, the table of the organization's own fields beside
     * it, and the ID both are read by.
     *
     * @var array<string, array{0: string, 1: string|null, 2: string}>
     */
    private const array FROM = [
        'donors' => ['dp', 'dpudf', 'donor_id'],
        'gifts' => ['dpgift', 'dpgiftudf', 'gift_id'],
        'contacts' => ['dpcontact', null, 'contact_id'],
    ];

    /**
     * How many answers one list of codes may take. No organization comes
     * near it: past it, DonorPerfect is giving the list without end.
     */
    private const int MOST_ANSWERS = 100;

    public function __construct(private DonorPerfectApi $api) {}

    public function describe(): string
    {
        $donors = $this->count('dp');

        return 'Connected to DonorPerfect. It holds '.number_format($donors).($donors === 1 ? ' donor.' : ' donors.');
    }

    public function codes(string $field): array
    {
        $codes = [];
        $last = null;

        for ($answer = 0; $answer < self::MOST_ANSWERS; $answer++) {
            $after = $last === null ? '' : ' AND code > '.DonorPerfectApi::quote($last);
            $found = $this->api->select('SELECT TOP '.DonorPerfectApi::MOST.' code, description, inactive, goal, start_date, end_date FROM dpcodes WHERE field_name = '.DonorPerfectApi::quote($field)."{$after} ORDER BY code");

            if ($found === []) {
                return $field === 'GL_CODE' ? $this->withThoseNamed($codes) : $codes;
            }

            $codes = [...$codes, ...$found];
            $last = $found[count($found) - 1]->text('code');
        }

        throw $this->withoutEnd('codes');
    }

    public function pairs(): array
    {
        $pairs = array_map(fn (string $campaign): array => ['campaign' => $campaign, 'solicitation' => ''], $this->namedByGifts('campaign'));

        // For each batch of solicitations, the campaigns they were used with.
        foreach (array_chunk($this->namedByGifts('solicit_code'), 50) as $solicitations) {
            $named = implode(', ', array_map(DonorPerfectApi::quote(...), $solicitations));
            $used = $this->api->select('SELECT DISTINCT TOP '.DonorPerfectApi::MOST." campaign, solicit_code FROM dpgift WHERE record_type = 'G' AND solicit_code IN ({$named}) ORDER BY solicit_code, campaign");

            if (count($used) >= DonorPerfectApi::MOST) {
                $used = array_merge(...array_map($this->campaignsWith(...), $solicitations));
            }

            foreach ($used as $record) {
                $pairs[] = ['campaign' => $record->text('campaign'), 'solicitation' => $record->text('solicit_code')];
            }
        }

        return $pairs;
    }

    public function donors(?array $cursor, int $limit): Page
    {
        return $this->page('donors', $cursor, $limit);
    }

    public function gifts(?array $cursor, int $limit): Page
    {
        return $this->page('gifts', $cursor, $limit);
    }

    public function contacts(?array $cursor, int $limit): Page
    {
        return $this->page('contacts', $cursor, $limit);
    }

    public function softCredits(array $giftIds): array
    {
        return $this->giftsWhere('glink', $giftIds, " AND record_type = 'S'");
    }

    public function giftsNamed(array $giftIds): array
    {
        return $this->giftsWhere('gift_id', $giftIds);
    }

    /**
     * The next records of a kind after the ID the cursor stands at. The
     * last page is an empty one: DonorPerfect may give fewer records than
     * were asked for, so a short page does not mean there are no more.
     *
     * @param  array<mixed>|null  $cursor
     */
    private function page(string $kind, ?array $cursor, int $limit): Page
    {
        [$table, $own, $id] = self::FROM[$kind];
        $columns = $this->columnsOf($kind, $cursor);

        if ($columns === null) {
            return new Page([], null, 0);
        }

        $after = is_string($cursor['after'] ?? null) && ctype_digit($cursor['after']) ? $cursor['after'] : '0';
        $limit = max(1, min(DonorPerfectApi::MOST, $limit));

        $selected = implode(', ', [...array_map(fn (string $column): string => "t.{$column}", $columns['t']), ...array_map(fn (string $column): string => "u.{$column}", $columns['u'])]);
        $joined = $own === null || $columns['u'] === [] ? '' : " LEFT JOIN {$own} u ON u.{$id} = t.{$id}";
        $records = $this->api->select("SELECT TOP {$limit} {$selected} FROM {$table} t{$joined} WHERE t.{$id} > {$after} ORDER BY t.{$id}");
        $last = $after;

        foreach ($records as $record) {
            $next = $record->id($id);

            if ($next === '' || (int) $next <= (int) $last) {
                throw new RuntimeException("DonorPerfect did not give its {$kind} in the order asked for, so DonorOS cannot tell whether one was passed over.");
            }

            $last = $next;
        }

        return new Page(
            $records,
            $records === [] ? null : ['after' => $last, 'columns' => $columns],
            $cursor === null ? $this->count($table) : null,
        );
    }

    /**
     * The columns to read of a kind, from its own table and from the
     * organization's fields beside it, as the cursor keeps them or as one
     * record shows them. Null when the table holds no record.
     *
     * @param  array<mixed>|null  $cursor
     * @return array{t: list<string>, u: list<string>}|null
     */
    private function columnsOf(string $kind, ?array $cursor): ?array
    {
        [$table, $own, $id] = self::FROM[$kind];
        $kept = $cursor['columns'] ?? null;
        $wanted = self::COLUMNS[$kind];

        if (is_array($kept)) {
            $known = fn (mixed $columns): array => array_values(array_intersect($wanted, is_array($columns) ? $columns : []));

            return ['t' => $known($kept['t'] ?? null), 'u' => $known($kept['u'] ?? null)];
        }

        $shown = $this->columnsShown($table);

        if ($shown === null) {
            return null;
        }

        $columns = array_values(array_filter($wanted, fn (string $column): bool => in_array(Record::name($column), $shown, true)));

        if (! in_array($id, $columns, true)) {
            throw new RuntimeException("DonorPerfect's table of {$kind} has no {$id}.");
        }

        $missing = array_values(array_diff($wanted, $columns));
        $ownShown = $own === null || $missing === [] ? [] : ($this->columnsShown($own) ?? []);

        return ['t' => $columns, 'u' => array_values(array_filter($missing, fn (string $column): bool => in_array(Record::name($column), $ownShown, true)))];
    }

    /**
     * The names of a table's columns, from one of its records. Its values
     * are not looked at. Null when the table is empty.
     *
     * @return list<string>|null
     */
    private function columnsShown(string $table): ?array
    {
        $record = $this->api->select("SELECT TOP 1 * FROM {$table}")[0] ?? null;

        return $record?->columns();
    }

    private function count(string $table): int
    {
        return (int) ($this->api->select("SELECT COUNT(*) AS records FROM {$table}")[0] ?? new Record([]))->text('records');
    }

    /**
     * Every code of a column that gifts name, once, in order.
     *
     * @return list<string>
     */
    private function namedByGifts(string $column): array
    {
        $codes = [];

        for ($answer = 0; $answer < self::MOST_ANSWERS; $answer++) {
            $after = DonorPerfectApi::quote($codes === [] ? '' : $codes[count($codes) - 1]);
            $found = $this->api->select('SELECT DISTINCT TOP '.DonorPerfectApi::MOST." {$column} FROM dpgift WHERE record_type = 'G' AND {$column} > {$after} ORDER BY {$column}");

            if ($found === []) {
                return $codes;
            }

            $codes = [...$codes, ...array_map(fn (Record $record): string => $record->text($column), $found)];
        }

        throw $this->withoutEnd('codes');
    }

    /**
     * The fund codes on the list, and those that gifts name and that are
     * on it no longer.
     *
     * @param  list<Record>  $codes
     * @return list<Record>
     */
    private function withThoseNamed(array $codes): array
    {
        $listed = array_map(fn (Record $code): string => mb_strtoupper($code->text('code')), $codes);

        foreach ($this->namedByGifts('gl_code') as $code) {
            if (! in_array(mb_strtoupper($code), $listed, true)) {
                $codes[] = new Record(['code' => $code]);
            }
        }

        return $codes;
    }

    /**
     * The campaigns one solicitation was used with. More than one answer
     * holds is past what a person could review.
     *
     * @return list<Record>
     */
    private function campaignsWith(string $solicitation): array
    {
        $found = $this->api->select('SELECT DISTINCT TOP '.DonorPerfectApi::MOST." campaign, solicit_code FROM dpgift WHERE record_type = 'G' AND solicit_code = ".DonorPerfectApi::quote($solicitation).' ORDER BY campaign');

        return count($found) < DonorPerfectApi::MOST ? $found : throw $this->withoutEnd('campaigns of one solicitation');
    }

    /**
     * @param  list<string>  $ids
     * @return list<Record>
     */
    private function giftsWhere(string $column, array $ids, string $and = ''): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique(array_filter($ids, ctype_digit(...)))), 200) as $chunk) {
            $after = '0';

            do {
                $some = $this->api->select('SELECT TOP '.DonorPerfectApi::MOST." gift_id, donor_id, record_type, glink, alink, amount FROM dpgift WHERE {$column} IN (".implode(', ', $chunk)."){$and} AND gift_id > {$after} ORDER BY gift_id");
                $found = [...$found, ...$some];
                $last = $some === [] ? '' : $some[count($some) - 1]->id('gift_id');
                $moved = $last !== '' && (int) $last > (int) $after;
                $after = $last;
            } while ($moved);
        }

        return $found;
    }

    private function withoutEnd(string $what): RuntimeException
    {
        return new RuntimeException('DonorPerfect gave more '.$what.' than DonorOS can read as one list, so DonorOS stopped reading them.');
    }
}
