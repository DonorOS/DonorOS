<?php

declare(strict_types=1);

namespace DonorOS\Virtuous;

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Imports\ImportSource;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceUnavailableException;
use Closure;
use DonorOS\Virtuous\Api\VirtuousApi;
use DonorOS\Virtuous\Mapping\CampaignRows;
use DonorOS\Virtuous\Mapping\ContactRows;
use DonorOS\Virtuous\Mapping\FundRows;
use DonorOS\Virtuous\Mapping\GiftRows;
use DonorOS\Virtuous\Mapping\Mapped;
use DonorOS\Virtuous\Mapping\NoteRows;
use DonorOS\Virtuous\Mapping\Record;
use DonorOS\Virtuous\Reading\ContactDirectory;
use DonorOS\Virtuous\Reading\DirectoryLost;
use DonorOS\Virtuous\Reading\ReadPosition;
use Throwable;

/**
 * Virtuous, as a source DonorOS migrates from. It reads, and changes
 * nothing in Virtuous.
 *
 * Projects become funds, campaigns campaigns, contacts constituents and
 * households, gifts gifts, and contact notes notes. Each kind is read in
 * order of the records' IDs, a page at a time, from Virtuous's queries.
 *
 * Gifts and notes name a contact, so before either is read, whom each
 * contact's records go to is read from the contacts and kept while the
 * run lasts. A gift's campaign is the campaign of its segment, looked up
 * once for each segment.
 */
final class VirtuousSource implements ImportSource
{
    public const string KEY = 'virtuous';

    /**
     * The most segments the cursor remembers. Past it, it starts again, and
     * a segment is looked up once more.
     */
    private const int SEGMENTS_KEPT = 1000;

    /**
     * Where each kind is read from: the query, the field that holds a
     * record's ID, the record's name in a sentence, and the query's own
     * settings.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: array<string, mixed>}>
     */
    private const array QUERIES = [
        'funds' => ['/api/Project/Query', 'id', 'projects', []],
        'campaigns' => ['/api/Campaign/Query', 'campaignId', 'campaigns', []],
        // Archived contacts are brought over: their gifts are part of the history.
        'constituents' => ['/api/Contact/Query/FullContact', 'id', 'contacts', ['includeArchived' => true]],
        'gifts' => ['/api/Gift/Query/FullGift', 'id', 'gifts', []],
        'notes' => ['/api/ContactNote/Query', 'id', 'notes', []],
    ];

    public function __construct(
        private readonly VirtuousApi $api,
        private readonly ContactDirectory $directory,
        private readonly FundRows $funds,
        private readonly CampaignRows $campaigns,
        private readonly ContactRows $contacts,
        private readonly GiftRows $gifts,
        private readonly NoteRows $notes,
        private readonly int $pageSize = 500,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Virtuous';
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
            ImportType::Constituents => ContactRows::FIELDS,
            ImportType::Gifts => GiftRows::FIELDS,
            ImportType::Notes => NoteRows::FIELDS,
        };
    }

    public function isConnected(): bool
    {
        return $this->api->isConnected();
    }

    public function testConnection(): ConnectionCheck
    {
        $unexpected = new ConnectionCheck(false, 'Virtuous answered in a way DonorOS did not expect. Check EXT_VIRTUOUS_API_URL.');

        try {
            $organization = $this->api->find('/api/Organization/Current');
        } catch (ImportSourceUnavailableException $exception) {
            return new ConnectionCheck(false, $exception->getMessage());
        } catch (Throwable) {
            return $unexpected;
        }

        if ($organization === null) {
            return $unexpected;
        }

        $name = (new Record($organization))->text('organizationName');

        return new ConnectionCheck(true, $name === '' ? 'Connected to Virtuous.' : "Connected to {$name} in Virtuous.");
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings(['EXT_VIRTUOUS_API_KEY']);
    }

    public function page(ImportType $type, ?array $cursor): SourcePage
    {
        return match ($type) {
            ImportType::Funds => $this->plainly($type, $cursor, $this->funds->map(...), withTotal: true),
            ImportType::Campaigns => $this->plainly($type, $cursor, $this->campaigns->map(...), withTotal: true),
            // A contact is as many rows as it has individuals, so its count is not the rows'.
            ImportType::Constituents => $this->plainly($type, $cursor, $this->contacts->map(...), withTotal: false),
            ImportType::Gifts, ImportType::Notes => $this->throughContacts($type, $cursor ?? []),
        };
    }

    /**
     * A kind whose records need nothing else to be read.
     *
     * @param  array<mixed>|null  $cursor
     * @param  Closure(Record): Mapped  $map
     */
    private function plainly(ImportType $type, ?array $cursor, Closure $map, bool $withTotal): SourcePage
    {
        [$path, $idKey, $what, $body] = self::QUERIES[$type->value];

        $read = $this->read($path, $idKey, $body, ReadPosition::from($cursor));
        [$rows, $leftOut] = $this->mapAll($read['records'], $map);

        if ($read['isLast']) {
            $read['position']->finish($what);
        }

        return new SourcePage(
            rows: $rows,
            next: $read['isLast'] ? null : $read['position']->toCursor(),
            total: $withTotal ? $read['total'] : null,
            leftOut: $leftOut,
        );
    }

    /**
     * Gifts or notes: first whom each contact's records go to, a page of
     * contacts at a time, and then the records themselves.
     *
     * @param  array<mixed>  $cursor
     */
    private function throughContacts(ImportType $type, array $cursor): SourcePage
    {
        $token = is_string($cursor['directory'] ?? null) ? $cursor['directory'] : null;
        $isBuilt = ($cursor['built'] ?? false) === true;
        $records = is_array($cursor['records'] ?? null) ? $cursor['records'] : null;
        $segments = is_array($cursor['segments'] ?? null) ? $cursor['segments'] : [];

        // The cache let the directory go while the run waited: it is read again, and the records carry on from where they stood.
        if ($token === null || ! $this->directory->isKept($token)) {
            return $this->beginDirectory($records, $segments);
        }

        if (! $isBuilt) {
            $contacts = is_array($cursor['contacts'] ?? null) ? $cursor['contacts'] : null;
            [$path, $idKey, , $body] = self::QUERIES['constituents'];
            $read = $this->read($path, $idKey, $body, ReadPosition::from($contacts));
            $this->directory->add($token, $read['records']);

            return new SourcePage([], [
                'directory' => $token,
                'built' => $read['isLast'],
                'contacts' => $read['isLast'] ? null : $read['position']->toCursor(),
                'records' => $records,
                'segments' => $segments,
            ]);
        }

        [$path, $idKey, $what, $body] = self::QUERIES[$type->value];
        $read = $this->read($path, $idKey, $body, ReadPosition::from($records));

        if ($type === ImportType::Gifts) {
            $segments = $this->segmentsOf($read['records'], $segments);
            $map = fn (Record $gift): Mapped => $this->gifts->map($gift, $this->donor($token, $gift), $segments[$gift->id('segmentId')] ?? '');
        } else {
            $map = fn (Record $note): Mapped => $this->notes->map($note, $this->directory->find($token, $note->id('contactId')) ?? 'C-'.$note->id('contactId'));
        }

        try {
            [$rows, $leftOut] = $this->mapAll($read['records'], $map);
        } catch (DirectoryLost) {
            // Nothing of this page is handed over: it is read again once the directory is.
            $this->directory->forget($token);

            return $this->beginDirectory($records, $segments);
        }

        if ($read['isLast']) {
            $this->directory->forget($token);
            $read['position']->finish($what);
        }

        return new SourcePage(
            rows: $rows,
            next: $read['isLast'] ? null : ['directory' => $token, 'built' => true, 'contacts' => null, 'records' => $read['position']->toCursor(), 'segments' => $segments],
            total: $read['total'],
            leftOut: $leftOut,
        );
    }

    /**
     * Start reading whom each contact's records go to, from the first
     * contact. The gifts or notes carry on from where they stood.
     *
     * @param  array<mixed>|null  $records
     * @param  array<mixed>  $segments
     */
    private function beginDirectory(?array $records, array $segments): SourcePage
    {
        $token = bin2hex(random_bytes(16));
        $this->directory->begin($token);

        return new SourcePage([], ['directory' => $token, 'built' => false, 'contacts' => null, 'records' => $records, 'segments' => $segments]);
    }

    /**
     * Who gave a gift. A gift to an organization is the organization's,
     * whichever of its people it names. A household's is the individual it
     * names, or the household's primary individual.
     */
    private function donor(string $token, Record $gift): string
    {
        $contactId = $gift->id('contactId');
        $named = $gift->id('contactIndividualId');
        $whom = $contactId === '' ? null : $this->directory->find($token, $contactId);

        return match (true) {
            $whom !== null && ContactRows::isOrganization($whom) => $whom,
            $named !== '' => 'I-'.$named,
            $whom !== null => $whom,
            $contactId !== '' => 'C-'.$contactId,
            default => '',
        };
    }

    /**
     * The campaign of each segment the gifts name, looked up once.
     *
     * @param  list<Record>  $gifts
     * @param  array<mixed>  $known  The campaign of each segment looked up so far, by the segment's ID.
     * @return array<string, string>
     */
    private function segmentsOf(array $gifts, array $known): array
    {
        $segments = [];

        foreach ($known as $segmentId => $campaignId) {
            if (is_string($campaignId)) {
                $segments[(string) $segmentId] = $campaignId;
            }
        }

        foreach ($gifts as $gift) {
            $segmentId = $gift->id('segmentId');

            if ($segmentId === '' || isset($segments[$segmentId])) {
                continue;
            }

            if (count($segments) >= self::SEGMENTS_KEPT) {
                $segments = [];
            }

            $segment = $this->api->find("/api/Segment/{$segmentId}");
            $segments[$segmentId] = $segment === null ? '' : (new Record($segment))->id('campaignId');
        }

        return $segments;
    }

    /**
     * A page of a query, and where reading stands after it.
     *
     * @param  array<string, mixed>  $body
     * @return array{records: list<Record>, position: ReadPosition, isLast: bool, total: int|null}
     */
    private function read(string $path, string $idKey, array $body, ReadPosition $position): array
    {
        $take = max(1, min(1000, $this->pageSize));
        $answer = $this->api->query($path, $position->skip, $take, $body);
        $records = array_map(fn (array $values): Record => new Record($values), $answer['list']);

        [$fresh, $position] = $position->advance($records, $answer['total'], $idKey);

        return [
            'records' => $fresh,
            'position' => $position,
            // A page with fewer than were asked for is the last.
            'isLast' => count($records) < $take,
            'total' => $answer['total'],
        ];
    }

    /**
     * @param  list<Record>  $records
     * @param  Closure(Record): Mapped  $map
     * @return array{0: list<array<string, string>>, 1: array<string, int>}
     */
    private function mapAll(array $records, Closure $map): array
    {
        $rows = [];
        $leftOut = [];

        foreach ($records as $record) {
            $mapped = $map($record);
            $rows = [...$rows, ...$mapped->rows];

            if ($mapped->leftOut !== null) {
                $leftOut[$mapped->leftOut] = ($leftOut[$mapped->leftOut] ?? 0) + 1;
            }
        }

        return [$rows, $leftOut];
    }
}
