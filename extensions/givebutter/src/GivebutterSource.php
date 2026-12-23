<?php

declare(strict_types=1);

namespace DonorOS\Givebutter;

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Imports\ImportSource;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceUnavailableException;
use Closure;
use DonorOS\Givebutter\Api\GivebutterApi;
use DonorOS\Givebutter\Api\ListNotGiven;
use DonorOS\Givebutter\Mapping\CampaignRows;
use DonorOS\Givebutter\Mapping\ConstituentRows;
use DonorOS\Givebutter\Mapping\FundRows;
use DonorOS\Givebutter\Mapping\GiftRows;
use DonorOS\Givebutter\Mapping\Mapped;
use DonorOS\Givebutter\Mapping\NoteRows;
use DonorOS\Givebutter\Mapping\Record;
use DonorOS\Givebutter\Reading\DirectoryLost;
use DonorOS\Givebutter\Reading\HouseholdDirectory;
use DonorOS\Givebutter\Reading\ReadPosition;
use Throwable;

/**
 * Givebutter, as a source DonorOS migrates from. It reads, and changes
 * nothing in Givebutter.
 *
 * Funds become funds, campaigns campaigns, contacts constituents and
 * households, transactions gifts and refunds, and the notes and logged
 * activities of a contact notes. Each list is read a page at a time.
 *
 * Two kinds take more than their own list. The contacts come after the
 * households, which say who is in each. The notes are asked for contact by
 * contact, as Givebutter lists them in no other way.
 */
final class GivebutterSource implements ImportSource
{
    public const string KEY = 'givebutter';

    public const string CLOSED_FEEDS = 'contacts whose activities Givebutter did not give';

    /**
     * How long a step goes on asking about one record after another, in
     * seconds. What it has read is saved only once it ends.
     */
    private const int LONGEST_STEP = 15;

    /**
     * Where each list is read from: its path, its order, what its records
     * are in a sentence, and how it is asked to be sorted.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: array<string, string>}>
     */
    private const array LISTS = [
        'funds' => ['/v1/funds', ReadPosition::ANY, 'funds', []],
        'campaigns' => ['/v1/campaigns', ReadPosition::ANY, 'campaigns', []],
        'households' => ['/v1/households', ReadPosition::ANY, 'households', []],
        'members' => ['/v1/households/{household}/contacts', ReadPosition::ANY, 'contacts of a household', []],
        'contacts' => ['/v1/contacts', ReadPosition::BY_CREATED, 'contacts', ['sortBy' => 'created_at']],
        'activities' => ['/v1/contacts/{contact}/activities', ReadPosition::ANY, 'activities of a contact', []],
        'transactions' => ['/v1/transactions', ReadPosition::BY_CREATED, 'transactions', ['sortBy' => 'created_at']],
    ];

    public function __construct(
        private readonly GivebutterApi $api,
        private readonly HouseholdDirectory $directory,
        private readonly FundRows $funds,
        private readonly CampaignRows $campaigns,
        private readonly ConstituentRows $constituents,
        private readonly GiftRows $gifts,
        private readonly NoteRows $notes,
        private readonly int $pageSize = GivebutterApi::MOST,
        private readonly int $requestsPerStep = 15,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Givebutter';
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
     * Givebutter's reference offers a key no way to ask which account it
     * reads, so the number of campaigns is told, for a person to know the
     * account by.
     */
    public function testConnection(): ConnectionCheck
    {
        try {
            $total = $this->api->list('/v1/campaigns', page: 1, perPage: 1)->total;
        } catch (ImportSourceUnavailableException $exception) {
            return new ConnectionCheck(false, $exception->getMessage());
        } catch (Throwable) {
            return new ConnectionCheck(false, 'Givebutter answered in a way DonorOS did not expect. Check EXT_GIVEBUTTER_API_URL.');
        }

        return new ConnectionCheck(true, $total === null
            ? 'Connected to Givebutter.'
            : 'Connected to Givebutter, to an account with '.number_format($total).' '.($total === 1 ? 'campaign' : 'campaigns').'.');
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings(['EXT_GIVEBUTTER_API_KEY']);
    }

    public function page(ImportType $type, ?array $cursor): SourcePage
    {
        return match ($type) {
            ImportType::Funds => $this->plainly('funds', $cursor, $this->funds->map(...)),
            ImportType::Campaigns => $this->plainly('campaigns', $cursor, $this->campaigns->map(...)),
            ImportType::Constituents => $this->constituentsPage($cursor ?? []),
            ImportType::Gifts => $this->plainly('transactions', $cursor, $this->gifts->map(...)),
            ImportType::Notes => $this->notesPage($cursor ?? []),
        };
    }

    /**
     * A list whose records need nothing else to be read.
     *
     * @param  array<mixed>|null  $cursor
     * @param  Closure(Record): Mapped  $map
     */
    private function plainly(string $list, ?array $cursor, Closure $map): SourcePage
    {
        $read = $this->read($list, $cursor);

        return $this->pageOf(array_map($map, $read['records']), $read['next'], $read['total']);
    }

    /**
     * Constituents: first the households, with who is in each, and then the
     * contacts.
     *
     * @param  array<mixed>  $cursor
     */
    private function constituentsPage(array $cursor): SourcePage
    {
        $token = $this->text($cursor, 'directory');
        $contacts = $this->position($cursor, 'contacts');

        // The cache let the directory go while the run waited: the households are read again, and the contacts carry on from where they stood.
        if ($token === null || ! $this->directory->isKept($token)) {
            return $this->beginDirectory($contacts);
        }

        try {
            if (($cursor['built'] ?? false) !== true) {
                return new SourcePage([], ['directory' => $token, ...$this->householdsStep($token, $cursor), 'contacts' => $contacts]);
            }

            $read = $this->read('contacts', $contacts);
            $households = $this->directory->find($token, array_map(fn (Record $contact): string => $contact->id('id'), $read['records']));
        } catch (DirectoryLost) {
            $this->directory->forget($token);

            return $this->beginDirectory($contacts);
        }

        if ($read['next'] === null) {
            $this->directory->forget($token);
        }

        return $this->pageOf(
            array_map(fn (Record $contact): Mapped => $this->constituents->map($contact, $households[$contact->id('id')] ?? ''), $read['records']),
            $read['next'] === null ? null : ['directory' => $token, 'built' => true, 'contacts' => $read['next']],
            $read['total'],
        );
    }

    /**
     * Start reading the households, from the first. The contacts carry on
     * from where they stood.
     *
     * @param  array<mixed>|null  $contacts
     */
    private function beginDirectory(?array $contacts): SourcePage
    {
        $token = bin2hex(random_bytes(16));
        $this->directory->begin($token);

        return new SourcePage([], ['directory' => $token, 'built' => false, 'contacts' => $contacts]);
    }

    /**
     * Read who is in a page of households, or in those that did not say.
     *
     * @param  array<mixed>  $cursor
     * @return array<string, mixed> Where the households stand after it.
     */
    private function householdsStep(string $token, array $cursor): array
    {
        $households = $this->position($cursor, 'households');
        $isLast = ($cursor['last'] ?? false) === true;
        $waiting = $this->ids($cursor, 'waiting');
        $members = [];

        if ($waiting === []) {
            $read = $this->read('households', $households);
            $households = $read['next'];
            $isLast = $households === null;

            foreach ($read['records'] as $household) {
                // The reference does not promise that a household comes with its contacts.
                if (! $household->has('contacts')) {
                    $waiting[] = $household->id('id');
                }

                foreach ($household->records('contacts') as $contact) {
                    $members[$contact->id('id')] = $household->id('id');
                }
            }

            $waiting = array_values(array_filter($waiting, fn (string $id): bool => $id !== ''));
            $reading = null;
        } else {
            [$waiting, $reading] = $this->eachOf('members', $waiting, $this->position($cursor, 'reading'), function (string $householdId, array $contacts) use (&$members): void {
                foreach ($contacts as $contact) {
                    $members[$contact->id('id')] = $householdId;
                }
            }, function (string $householdId, ListNotGiven $refusal): void {
                // A household that is gone has no one in it. A refusal is the key's: everyone would come in without a household.
                if ($refusal->status === 403) {
                    throw GivebutterApi::notAllowed();
                }
            });
        }

        unset($members['']);
        $this->directory->add($token, $members);

        return [
            'built' => $isLast && $waiting === [],
            'households' => $households,
            'last' => $isLast,
            'waiting' => $waiting,
            'reading' => $reading,
        ];
    }

    /**
     * Notes: a page of contacts, with the note each keeps, and then the
     * activities of those contacts, one contact after another.
     *
     * @param  array<mixed>  $cursor
     */
    private function notesPage(array $cursor): SourcePage
    {
        $waiting = $this->ids($cursor, 'waiting');

        if ($waiting === []) {
            $read = $this->read('contacts', $this->position($cursor, 'contacts'));
            $idsOf = fn (array $contacts): array => array_values(array_map(fn (Record $contact): string => $contact->id('id'), $contacts));
            $waiting = $idsOf($read['records']);

            return $this->pageOf(
                array_map($this->notes->contactNote(...), $read['records']),
                $this->notesCursor(
                    contacts: $read['next'],
                    waiting: $waiting,
                    archived: $idsOf(array_filter($read['records'], fn (Record $contact): bool => $contact->text('archived_at') !== '')),
                    reading: null,
                ),
                total: null,
            );
        }

        $archived = $this->ids($cursor, 'archived');
        $mapped = [];

        [$waiting, $reading] = $this->eachOf(
            'activities',
            $waiting,
            $this->position($cursor, 'reading'),
            function (string $contactId, array $activities) use (&$mapped): void {
                foreach ($activities as $activity) {
                    $mapped[] = $this->notes->activity($activity, $contactId);
                }
            },
            function (string $contactId, ListNotGiven $refusal) use (&$mapped, $archived): void {
                // Refused for a contact that is in use, it is the key that may not read activities: no one's would be given.
                if ($refusal->status === 403 && ! in_array($contactId, $archived, true)) {
                    throw GivebutterApi::notAllowed();
                }

                $mapped[] = Mapped::leftOut(self::CLOSED_FEEDS);
            },
        );

        return $this->pageOf($mapped, $this->notesCursor($this->position($cursor, 'contacts'), $waiting, $archived, $reading), total: null);
    }

    /**
     * Where the notes stand, or null once the activities of the last contact
     * are read.
     *
     * @param  array<mixed>|null  $contacts
     * @param  list<string>  $waiting
     * @param  list<string>  $archived
     * @param  array<mixed>|null  $reading
     * @return array<string, mixed>|null
     */
    private function notesCursor(?array $contacts, array $waiting, array $archived, ?array $reading): ?array
    {
        return $contacts === null && $waiting === []
            ? null
            : ['contacts' => $contacts, 'waiting' => $waiting, 'archived' => $archived, 'reading' => $reading];
    }

    /**
     * Read the list of one record after another, for as many requests as a
     * step makes, or until they have taken long enough.
     *
     * @param  'activities'|'members'  $list
     * @param  list<string>  $waiting  The IDs of the records whose lists are still to be read.
     * @param  array<mixed>|null  $reading  Where the list of the first of them stands.
     * @param  Closure(string, list<Record>): void  $take
     * @param  Closure(string, ListNotGiven): void  $refused  What a list that is not given comes to.
     * @return array{0: list<string>, 1: array<string, mixed>|null} The IDs still waiting, and where the first of them stands.
     */
    private function eachOf(string $list, array $waiting, ?array $reading, Closure $take, Closure $refused): array
    {
        $until = now()->addSeconds(self::LONGEST_STEP);

        for ($asked = 0; $waiting !== [] && ($asked === 0 || ($asked < $this->requestsPerStep && now()->lessThan($until))); $asked++) {
            try {
                $read = $this->read($list, $reading, $waiting[0]);
                $take($waiting[0], $read['records']);
                $reading = $read['next'];
            } catch (ListNotGiven $refusal) {
                $refused($waiting[0], $refusal);
                $reading = null;
            }

            if ($reading === null) {
                $waiting = array_slice($waiting, 1);
            }
        }

        return [$waiting, $reading];
    }

    /**
     * The next page of a list: its records, each once, and where reading
     * stands after it. After the last page that is nowhere, and what may
     * have missed a record is refused.
     *
     * @param  array<mixed>|null  $cursor
     * @param  string|null  $of  The ID of the record the list belongs to.
     * @return array{records: list<Record>, next: array<string, mixed>|null, total: int|null}
     */
    private function read(string $list, ?array $cursor, ?string $of = null): array
    {
        [$path, $order, $what, $sort] = self::LISTS[$list];
        $position = ReadPosition::from($order, $cursor);
        $perPage = max(1, min(GivebutterApi::MOST, $this->pageSize));

        $page = $this->api->list($path, $position->page, $perPage, $sort, $of);
        [$fresh, $position] = $position->advance($page->records, $page->total, $what);

        // A list that does not say where it ends is at its end once a page brings nothing new, or when it was all given at once.
        $isLast = $page->isLast ?? ($fresh === [] || count($page->records) > $perPage);

        if ($isLast) {
            $position->finish($what);
        }

        return ['records' => $fresh, 'next' => $isLast ? null : $position->toCursor(), 'total' => $page->total];
    }

    /**
     * @param  list<Mapped>  $mapped
     * @param  array<string, mixed>|null  $next
     */
    private function pageOf(array $mapped, ?array $next, ?int $total): SourcePage
    {
        $leftOut = [];

        foreach ($mapped as $one) {
            foreach ($one->leftOut as $what => $count) {
                $leftOut[$what] = ($leftOut[$what] ?? 0) + $count;
            }
        }

        return new SourcePage(array_merge([], ...array_map(fn (Mapped $one): array => $one->rows, $mapped)), $next, $total, $leftOut);
    }

    /**
     * @param  array<mixed>  $cursor
     */
    private function text(array $cursor, string $key): ?string
    {
        return is_string($cursor[$key] ?? null) ? $cursor[$key] : null;
    }

    /**
     * @param  array<mixed>  $cursor
     * @return array<mixed>|null
     */
    private function position(array $cursor, string $key): ?array
    {
        return is_array($cursor[$key] ?? null) ? $cursor[$key] : null;
    }

    /**
     * @param  array<mixed>  $cursor
     * @return list<string>
     */
    private function ids(array $cursor, string $key): array
    {
        return is_array($cursor[$key] ?? null) ? array_values(array_filter($cursor[$key], is_string(...))) : [];
    }
}
