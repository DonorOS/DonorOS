<?php

declare(strict_types=1);

namespace DonorOS\Salesforce;

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Imports\ImportSource;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\Salesforce\Api\SalesforceApi;
use DonorOS\Salesforce\Api\Soql;
use DonorOS\Salesforce\Mapping\CampaignRows;
use DonorOS\Salesforce\Mapping\ConstituentRows;
use DonorOS\Salesforce\Mapping\FundRows;
use DonorOS\Salesforce\Mapping\FundShares;
use DonorOS\Salesforce\Mapping\GiftRows;
use DonorOS\Salesforce\Mapping\Mapped;
use DonorOS\Salesforce\Mapping\NoteRows;
use DonorOS\Salesforce\Mapping\Record;
use DonorOS\Salesforce\Mapping\SoftCredits;
use RuntimeException;
use Throwable;

/**
 * Salesforce with the Nonprofit Success Pack, as a source DonorOS migrates
 * from. It reads, and changes nothing in Salesforce.
 *
 * General Accounting Units become funds, campaigns campaigns, contacts and
 * organization accounts constituents, opportunities and their payments
 * gifts, and completed tasks and past events notes.
 *
 * Every list is read in order of its records' IDs, each page asking for the
 * records after the last ID of the page before. A record added or deleted
 * meanwhile moves no other, so none is passed over or read twice.
 */
final class SalesforceSource implements ImportSource
{
    public const string KEY = 'salesforce';

    /**
     * The most payments, allocations, or credits read for one page's
     * donations. A list that passes it is one Salesforce gives without end.
     */
    private const int MOST_DETAILS = 50_000;

    /**
     * The most records a page holds. The IDs of a page's donations go into
     * the address of a request, which can only be so long.
     */
    private const int LARGEST_PAGE = 200;

    /**
     * How many campaigns deep a campaign may be, below the first.
     */
    private const int CAMPAIGN_LEVELS = 4;

    public function __construct(
        private readonly SalesforceApi $api,
        private readonly FundRows $funds,
        private readonly CampaignRows $campaigns,
        private readonly ConstituentRows $constituents,
        private readonly GiftRows $gifts,
        private readonly NoteRows $notes,
        private readonly int $pageSize = 200,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return SalesforceExtension::NAME;
    }

    public function recordTypes(): array
    {
        return [ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes];
    }

    public function fields(ImportType $type): array
    {
        return match ($type) {
            ImportType::Funds => FundRows::FIELDS,
            ImportType::Campaigns => CampaignRows::FIELDS,
            ImportType::Constituents => ConstituentRows::FIELDS,
            ImportType::Gifts => GiftRows::FIELDS,
            ImportType::Notes => NoteRows::FIELDS,
        };
    }

    public function isConnected(): bool
    {
        return $this->api->isConnected();
    }

    /**
     * Whether Salesforce answers, and holds gifts where NPSP keeps them.
     */
    public function testConnection(): ConnectionCheck
    {
        try {
            $organization = $this->api->query(new Soql('Organization', ['Id', 'Name'], limit: 1))['list'][0] ?? [];

            if ($this->api->fieldsOf('npsp__General_Accounting_Unit__c') === null) {
                return new ConnectionCheck(false, $this->api->fieldsOf('GiftTransaction') === null
                    ? 'Salesforce answers, and shows no Nonprofit Success Pack to the user the app runs as. Give that user access to NPSP\'s objects, if it is installed.'
                    : 'This Salesforce organization keeps its gifts in Agentforce Nonprofit, formerly Nonprofit Cloud, which this source does not read. It reads the Nonprofit Success Pack (NPSP). Bring the records over as CSV files instead.');
            }
        } catch (ImportSourceUnavailableException $exception) {
            return new ConnectionCheck(false, $exception->getMessage());
        } catch (Throwable) {
            return new ConnectionCheck(false, 'Salesforce answered in a way DonorOS did not expect. Check EXT_SALESFORCE_URL.');
        }

        $name = (new Record($organization))->text('Name');

        return new ConnectionCheck(true, $name === '' ? 'Connected to Salesforce.' : "Connected to {$name} in Salesforce.");
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings(SalesforceApi::SETTINGS);
    }

    /**
     * The cursor names the list being read, the ID of the last record read
     * of it, and which of the columns that only some organizations have
     * this one has, so that each list's are asked about once.
     */
    public function page(ImportType $type, ?array $cursor): SourcePage
    {
        $lists = $this->lists($type);
        $names = array_keys($lists);
        $at = array_search($cursor['list'] ?? null, $names, true);

        // A kind is read from its beginning, and so is one whose cursor names a list of an earlier release. What was read before is found again by its ID.
        if ($at === false) {
            $at = 0;
            $cursor = null;
        }

        ['query' => $query, 'optional' => $optional, 'map' => $map] = $lists[$names[$at]];

        $has = is_array($cursor['has'] ?? null)
            ? array_values(array_intersect($optional, $cursor['has']))
            : $this->having($query->object, $optional);

        $read = $this->next(
            new Soql($query->object, [...$query->columns, ...$has], $query->where, $query->limit, $query->withArchived),
            is_string($cursor['after'] ?? null) ? $cursor['after'] : null,
        );

        $next = match (true) {
            ! $read['isLast'] => ['list' => $names[$at], 'after' => $read['last'], 'has' => $has],
            isset($names[$at + 1]) => ['list' => $names[$at + 1], 'after' => null, 'has' => null],
            default => null,
        };

        return $this->pageOf($map($read['records']), $next);
    }

    /**
     * The lists a kind of record is read from, one after the other.
     *
     * @return non-empty-array<string, array{query: Soql, optional: list<string>, map: callable(list<Record>): list<Mapped>}>
     */
    private function lists(ImportType $type): array
    {
        $limit = max(1, min(self::LARGEST_PAGE, $this->pageSize));
        $list = fn (string $object, array $columns, callable $map, array $optional = [], array $where = [], bool $withArchived = false): array => [
            'query' => new Soql($object, array_values($columns), array_values($where), $limit, $withArchived),
            'optional' => array_values($optional),
            'map' => $map,
        ];
        $each = fn (callable $map): callable => fn (array $records): array => array_values(array_map($map, $records));

        return match ($type) {
            ImportType::Funds => ['units' => $list('npsp__General_Accounting_Unit__c', FundRows::COLUMNS, $each($this->funds->map(...)))],
            ImportType::Campaigns => $this->campaignLists(fn (array $where): array => $list('Campaign', CampaignRows::COLUMNS, $each($this->campaigns->map(...)), where: $where)),
            // Organizations first: a person is joined to theirs once it is on file.
            ImportType::Constituents => [
                'accounts' => $list('Account', ConstituentRows::ORGANIZATION_COLUMNS, $each($this->constituents->organization(...)), ConstituentRows::ORGANIZATION_OPTIONAL, ['npe01__SYSTEMIsIndividual__c = false']),
                'people' => $list('Contact', ConstituentRows::CONTACT_COLUMNS, $each($this->constituents->person(...)), ConstituentRows::CONTACT_OPTIONAL),
            ],
            ImportType::Gifts => ['opportunities' => $list('Opportunity', GiftRows::COLUMNS, $this->withDetails(...), GiftRows::OPTIONAL)],
            // Salesforce archives activities after a year, and gives them only to a query that asks for what is archived or deleted.
            ImportType::Notes => [
                'tasks' => $list('Task', NoteRows::TASK_COLUMNS, $each($this->notes->task(...)), NoteRows::OPTIONAL, ['IsDeleted = false', 'IsRecurrence = false'], withArchived: true),
                'events' => $list('Event', NoteRows::EVENT_COLUMNS, $each($this->notes->event(...)), NoteRows::OPTIONAL, ['IsDeleted = false', 'IsRecurrence = false', 'IsChild = false'], withArchived: true),
            ],
        };
    }

    /**
     * Campaigns, a level at a time: first those that are part of no other,
     * then those that are part of these, and so on, so that each comes
     * after the campaign it is part of. The last level holds all that lies
     * deeper, too.
     *
     * @template TList
     *
     * @param  callable(list<string>): TList  $list
     * @return non-empty-array<string, TList>
     */
    private function campaignLists(callable $list): array
    {
        $lists = ['campaigns' => $list(['ParentId = null'])];

        for ($level = 1; $level <= self::CAMPAIGN_LEVELS; $level++) {
            $parent = str_repeat('Parent.', $level - 1);

            $lists["campaigns_{$level}"] = $list([
                "{$parent}ParentId != null",
                ...($level === self::CAMPAIGN_LEVELS ? [] : ["{$parent}Parent.ParentId = null"]),
            ]);
        }

        return $lists;
    }

    /**
     * A page of opportunities, with the payments, allocations, contact
     * roles, and soft credits of each.
     *
     * @param  list<Record>  $opportunities
     * @return list<Mapped>
     */
    private function withDetails(array $opportunities): array
    {
        $ids = array_map(fn (Record $opportunity): string => $opportunity->id('Id'), $opportunities);

        if ($ids === []) {
            return [];
        }

        $payments = $this->detailsOf($ids, 'npe01__OppPayment__c', GiftRows::PAYMENT_COLUMNS, 'npe01__Opportunity__c');
        $allocations = $this->detailsOf($ids, 'npsp__Allocation__c', FundShares::COLUMNS, 'npsp__Opportunity__c');
        $ofPayments = $payments === [] ? [] : $this->detailsOf($ids, 'npsp__Allocation__c', [...FundShares::COLUMNS, 'npsp__Payment__r.npe01__Opportunity__c'], 'npsp__Payment__r.npe01__Opportunity__c');
        $roles = $this->detailsOf($ids, 'OpportunityContactRole', SoftCredits::ROLE_COLUMNS, 'OpportunityId');
        $partial = $this->detailsOf($ids, 'npsp__Partial_Soft_Credit__c', SoftCredits::PARTIAL_COLUMNS, 'npsp__Opportunity__c');
        $accounts = $this->detailsOf($ids, 'npsp__Account_Soft_Credit__c', SoftCredits::ACCOUNT_COLUMNS, 'npsp__Opportunity__c');

        return array_map(function (Record $opportunity) use ($payments, $allocations, $ofPayments, $roles, $partial, $accounts): Mapped {
            $id = $opportunity->id('Id');

            return $this->gifts->map(
                $opportunity,
                $payments[$id] ?? [],
                [...$allocations[$id] ?? [], ...$ofPayments[$id] ?? []],
                $roles[$id] ?? [],
                $partial[$id] ?? [],
                $accounts[$id] ?? [],
            );
        }, $opportunities);
    }

    /**
     * Every record of an object that belongs to one of these opportunities,
     * by the opportunity's ID, in order of their own.
     *
     * @param  non-empty-list<string>  $opportunities
     * @param  list<string>  $columns
     * @param  string  $belongsTo  The column that holds the opportunity's ID.
     * @return array<string, list<Record>>
     */
    private function detailsOf(array $opportunities, string $object, array $columns, string $belongsTo): array
    {
        $query = new Soql($object, $columns, [Soql::in($belongsTo, $opportunities)]);
        $details = [];
        $count = 0;
        $after = null;

        do {
            $read = $this->next($query, $after);
            $after = $read['last'];
            $count += count($read['records']);

            if ($count > self::MOST_DETAILS) {
                throw new RuntimeException('Salesforce gave more than '.number_format(self::MOST_DETAILS)." records of {$object} for one page of donations, so DonorOS stopped reading them.");
            }

            foreach ($read['records'] as $record) {
                $details[$record->id($belongsTo)][] = $record;
            }
        } while (! $read['isLast']);

        return $details;
    }

    /**
     * The records after an ID, in order, and the ID to go on from.
     *
     * @return array{records: list<Record>, last: string|null, isLast: bool}
     */
    private function next(Soql $query, ?string $after): array
    {
        $answer = $this->api->query($query->after($after));
        $records = [];
        $seen = $after === null ? [] : [$after => true];

        foreach ($answer['list'] as $values) {
            $record = new Record($values);
            $id = $record->id('Id');

            if ($id === '') {
                throw new RuntimeException("Salesforce gave a record of {$query->object} without its ID.");
            }

            if (isset($seen[$id])) {
                throw new RuntimeException("Salesforce gave a record of {$query->object} twice, so DonorOS cannot tell whether another was passed over.");
            }

            $seen[$id] = true;
            $records[] = $record;
            $after = $id;
        }

        return ['records' => $records, 'last' => $after, 'isLast' => $answer['isLast']];
    }

    /**
     * Which of these columns the organization has and the user may read. A
     * query that names one it does not have is refused whole, so Salesforce
     * is asked first.
     *
     * @param  list<string>  $optional
     * @return list<string>
     */
    private function having(string $object, array $optional): array
    {
        return $optional === [] ? [] : array_values(array_intersect($optional, $this->api->fieldsOf($object) ?? []));
    }

    /**
     * @param  list<Mapped>  $mapped
     * @param  array<string, mixed>|null  $next
     */
    private function pageOf(array $mapped, ?array $next): SourcePage
    {
        $rows = [];
        $leftOut = [];

        foreach ($mapped as $one) {
            array_push($rows, ...$one->rows);

            foreach ($one->leftOut as $what => $count) {
                $leftOut[$what] = ($leftOut[$what] ?? 0) + $count;
            }
        }

        return new SourcePage($rows, $next, leftOut: $leftOut);
    }
}
