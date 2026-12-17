<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang;

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Imports\ImportSource;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\Bloomerang\Api\BloomerangApi;
use DonorOS\Bloomerang\Mapping\CampaignRows;
use DonorOS\Bloomerang\Mapping\ConstituentRows;
use DonorOS\Bloomerang\Mapping\FundRows;
use DonorOS\Bloomerang\Mapping\GiftRows;
use DonorOS\Bloomerang\Mapping\Mapped;
use DonorOS\Bloomerang\Mapping\NoteRows;
use DonorOS\Bloomerang\Mapping\Record;
use DonorOS\Bloomerang\Reading\ReadPosition;
use RuntimeException;
use Throwable;

/**
 * Bloomerang, as a source DonorOS migrates from. It reads, and changes
 * nothing in Bloomerang.
 *
 * Funds become funds, campaigns campaigns, constituents constituents and
 * households, transactions gifts and refunds, and notes and interactions
 * notes. Each list is read a page at a time: constituents in order of
 * their IDs, transactions, notes, and interactions in the order they were
 * created, and funds and campaigns in Bloomerang's own order.
 */
final class BloomerangSource implements ImportSource
{
    public const string KEY = 'bloomerang';

    /**
     * The most email addresses, phone numbers, soft credits, or refunds read
     * for one page's records. Fifty records come nowhere near it: a list that
     * passes it is one that Bloomerang gives without end.
     */
    private const int MOST_DETAILS = 10_000;

    /**
     * Where each list is read from: its path, its order, what its records
     * are in a sentence, and how it is asked to be sorted.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: array<string, string>}>
     */
    private const array LISTS = [
        'funds' => ['/funds', ReadPosition::ANY, 'funds', []],
        'campaigns' => ['/campaigns', ReadPosition::ANY, 'campaigns', []],
        'constituents' => ['/constituents', ReadPosition::BY_ID, 'constituents', ['orderBy' => 'Id', 'orderDirection' => 'Asc']],
        'transactions' => ['/transactions', ReadPosition::BY_CREATED, 'transactions', ['orderBy' => 'CreatedDate', 'orderDirection' => 'Asc']],
        'notes' => ['/notes', ReadPosition::BY_CREATED, 'notes', ['orderBy' => 'CreatedDate', 'orderDirection' => 'Asc']],
        'interactions' => ['/interactions', ReadPosition::BY_CREATED, 'interactions', ['orderBy' => 'CreatedDate', 'orderDirection' => 'Asc']],
    ];

    public function __construct(
        private readonly BloomerangApi $api,
        private readonly FundRows $funds,
        private readonly CampaignRows $campaigns,
        private readonly ConstituentRows $constituents,
        private readonly GiftRows $gifts,
        private readonly NoteRows $notes,
        private readonly int $pageSize = BloomerangApi::MOST,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Bloomerang';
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

    public function testConnection(): ConnectionCheck
    {
        try {
            $name = (new Record($this->api->one('/database')))->text('Name');
        } catch (ImportSourceUnavailableException $exception) {
            return new ConnectionCheck(false, $exception->getMessage());
        } catch (Throwable) {
            return new ConnectionCheck(false, 'Bloomerang answered in a way DonorOS did not expect. Check EXT_BLOOMERANG_API_URL.');
        }

        return new ConnectionCheck(true, $name === '' ? 'Connected to Bloomerang.' : "Connected to {$name} in Bloomerang.");
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings(['EXT_BLOOMERANG_API_KEY']);
    }

    public function page(ImportType $type, ?array $cursor): SourcePage
    {
        return match ($type) {
            ImportType::Funds => $this->read('funds', $cursor, $this->funds->map(...)),
            ImportType::Campaigns => $this->read('campaigns', $cursor, $this->campaigns->map(...)),
            ImportType::Constituents => $this->constituentsPage($cursor),
            ImportType::Gifts => $this->transactionsPage($cursor),
            ImportType::Notes => $this->notesPage($cursor ?? []),
        };
    }

    /**
     * A list whose records need nothing else to be read.
     *
     * @param  array<mixed>|null  $cursor
     * @param  callable(Record): Mapped  $map
     */
    private function read(string $list, ?array $cursor, callable $map): SourcePage
    {
        $read = $this->next($list, $cursor);

        return $this->pageOf($read, array_map($map, $read['records']), total: $read['total']);
    }

    /**
     * Constituents, with every email address and phone number of those that
     * have more than the primary one.
     *
     * @param  array<mixed>|null  $cursor
     */
    private function constituentsPage(?array $cursor): SourcePage
    {
        $read = $this->next('constituents', $cursor);
        $records = $read['records'];

        $emails = $this->byConstituent('/emails', array_filter($records, ConstituentRows::hasMoreEmails(...)));
        $phones = $this->byConstituent('/phones', array_filter($records, ConstituentRows::hasMorePhones(...)));

        $mapped = array_map(fn (Record $constituent): Mapped => $this->constituents->map(
            $constituent,
            ConstituentRows::hasMoreEmails($constituent) ? ($emails[$constituent->id('Id')] ?? []) : null,
            ConstituentRows::hasMorePhones($constituent) ? ($phones[$constituent->id('Id')] ?? []) : null,
        ), $records);

        return $this->pageOf($read, $mapped, total: $read['total']);
    }

    /**
     * Transactions, with the soft credits their designations name and the
     * refunds made of them.
     *
     * @param  array<mixed>|null  $cursor
     */
    private function transactionsPage(?array $cursor): SourcePage
    {
        $read = $this->next('transactions', $cursor);
        $records = $read['records'];

        $softCredits = [];

        foreach ($this->all('/softcredits', 'id', GiftRows::softCreditIds($records)) as $softCredit) {
            $softCredits[$softCredit->id('Id')] = $softCredit;
        }

        $refundIds = array_values(array_unique(array_merge([], ...array_map(fn (Record $transaction): array => $transaction->ids('RefundIds'), $records))));
        $refunds = [];

        foreach ($this->all('/refunds', 'id', $refundIds) as $refund) {
            $refunds[$refund->id('TransactionId')][] = $refund;
        }

        $mapped = array_map(fn (Record $transaction): Mapped => $this->gifts->map($transaction, $softCredits, $refunds[$transaction->id('Id')] ?? []), $records);

        return $this->pageOf($read, $mapped, total: $read['total']);
    }

    /**
     * Notes, and then interactions, as one run of notes.
     *
     * @param  array<mixed>  $cursor
     */
    private function notesPage(array $cursor): SourcePage
    {
        $list = ($cursor['list'] ?? 'notes') === 'interactions' ? 'interactions' : 'notes';
        $position = is_array($cursor['position'] ?? null) ? $cursor['position'] : null;

        $read = $this->next($list, $position);
        $mapped = array_map($list === 'notes' ? $this->notes->note(...) : $this->notes->interaction(...), $read['records']);
        $page = $this->pageOf($read, $mapped, total: null);

        // The notes are read: the interactions follow, from the first.
        $next = match (true) {
            $page->next !== null => ['list' => $list, 'position' => $page->next],
            $list === 'notes' => ['list' => 'interactions', 'position' => null],
            default => null,
        };

        return new SourcePage($page->rows, $next, null, $page->leftOut);
    }

    /**
     * The next page of a list, and where reading stands after it.
     *
     * @param  array<mixed>|null  $cursor
     * @return array{records: list<Record>, position: ReadPosition, isLast: bool, total: int|null, what: string}
     */
    private function next(string $list, ?array $cursor): array
    {
        [$path, $order, $what, $sort] = self::LISTS[$list];
        $position = ReadPosition::from($order, $cursor);
        $take = $this->take();

        $answer = $this->api->list($path, $position->skip, $take, $sort);
        $records = array_map(fn (array $values): Record => new Record($values), $answer['list']);

        [$fresh, $position] = $position->advance($records, $answer['total'], $what);

        return [
            'records' => $fresh,
            'position' => $position,
            // A page with fewer than were asked for is the last.
            'isLast' => count($records) < $take,
            'total' => $answer['total'],
            'what' => $what,
        ];
    }

    /**
     * @param  array{records: list<Record>, position: ReadPosition, isLast: bool, total: int|null, what: string}  $read
     * @param  list<Mapped>  $mapped
     */
    private function pageOf(array $read, array $mapped, ?int $total): SourcePage
    {
        $rows = [];
        $leftOut = [];

        foreach ($mapped as $one) {
            $rows = [...$rows, ...$one->rows];

            foreach ($one->leftOut as $what => $count) {
                $leftOut[$what] = ($leftOut[$what] ?? 0) + $count;
            }
        }

        if ($read['isLast']) {
            $read['position']->finish($read['what']);
        }

        return new SourcePage($rows, $read['isLast'] ? null : $read['position']->toCursor(), $total, $leftOut);
    }

    /**
     * Every email address or phone number of these constituents, by the
     * constituent's ID.
     *
     * @param  array<Record>  $constituents
     * @return array<string, list<Record>>
     */
    private function byConstituent(string $path, array $constituents): array
    {
        $ids = array_values(array_map(fn (Record $constituent): string => $constituent->id('Id'), $constituents));
        $found = [];

        foreach ($this->all($path, 'constituent', $ids) as $record) {
            $found[$record->id('AccountId')][] = $record;
        }

        return $found;
    }

    /**
     * Every record of a list that one of the IDs names, page after page.
     *
     * @param  list<string>  $ids
     * @return list<Record>
     */
    private function all(string $path, string $filter, array $ids): array
    {
        $records = [];
        $take = $this->take();

        foreach (array_chunk($ids, BloomerangApi::MOST) as $chunk) {
            $skip = 0;

            do {
                if ($skip >= self::MOST_DETAILS) {
                    throw new RuntimeException('Bloomerang gave more than '.number_format(self::MOST_DETAILS)." records from [GET {$path}] for one page of records, so DonorOS stopped reading them.");
                }

                $answer = $this->api->list($path, $skip, $take, [$filter => $chunk]);
                $records = [...$records, ...array_map(fn (array $values): Record => new Record($values), $answer['list'])];
                $skip += count($answer['list']);
                // A full page means there may be more.
            } while (count($answer['list']) === $take);
        }

        return $records;
    }

    private function take(): int
    {
        return max(1, min(BloomerangApi::MOST, $this->pageSize));
    }
}
