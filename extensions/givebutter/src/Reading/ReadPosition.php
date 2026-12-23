<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Reading;

use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\Givebutter\Mapping\Record;
use RuntimeException;

/**
 * Where reading one list has got, kept in the run's cursor.
 *
 * Givebutter hands records over by page number, and offers no way to ask
 * for those after an ID. Contacts and transactions are read in the order
 * they were created, so that one added while they are read comes at the end.
 * The other lists offer no order, and one of them may put its newest record
 * first: a record added there moves the rest along, and the last of a page
 * comes again on the next.
 *
 * A record read twice is dropped. A record deleted from a page already read
 * would let another be passed over. Two things show it: Givebutter says it
 * holds fewer than it did, or fewer were read than it said it held when
 * reading began. Either way the run is read again.
 */
final readonly class ReadPosition
{
    public const string BY_CREATED = 'created';

    public const string ANY = 'any';

    /**
     * The most IDs a cursor remembers: those created at one moment, or the
     * last ones read of a list in no order, where a record that comes again
     * comes soon after.
     */
    public const int MOST_REMEMBERED = 5000;

    /**
     * @param  string  $order  BY_CREATED or ANY.
     * @param  int  $page  The page to ask for next.
     * @param  int  $seen  How many records have been read, each once.
     * @param  int|null  $expected  How many records Givebutter said it held when reading began.
     * @param  int|null  $total  How many it said it held with the last page.
     * @param  string|null  $last  The moment the last record read was created.
     * @param  list<string>  $ids  The IDs read at that moment, or the last ones read of a list in no order.
     */
    public function __construct(
        public string $order,
        public int $page = 1,
        public int $seen = 0,
        public ?int $expected = null,
        public ?int $total = null,
        public ?string $last = null,
        public array $ids = [],
    ) {}

    /**
     * @param  array<mixed>|null  $cursor
     */
    public static function from(string $order, ?array $cursor): self
    {
        $number = fn (string $key): ?int => is_int($cursor[$key] ?? null) ? $cursor[$key] : null;

        return new self(
            order: $order,
            page: $number('page') ?? 1,
            seen: $number('seen') ?? 0,
            expected: $number('expected'),
            total: $number('total'),
            last: is_string($cursor['last'] ?? null) ? $cursor['last'] : null,
            ids: is_array($cursor['ids'] ?? null) ? array_values(array_filter($cursor['ids'], is_string(...))) : [],
        );
    }

    /**
     * @return array{page: int, seen: int, expected: int|null, total: int|null, last: string|null, ids: list<string>}
     */
    public function toCursor(): array
    {
        return ['page' => $this->page, 'seen' => $this->seen, 'expected' => $this->expected, 'total' => $this->total, 'last' => $this->last, 'ids' => $this->ids];
    }

    /**
     * Take a page: the records not read before, in order, and where reading
     * stands after them.
     *
     * @param  list<Record>  $records  The page, as Givebutter gave it.
     * @param  int|null  $total  How many records the list holds now, when Givebutter says.
     * @param  string  $what  What the records are, in a sentence, such as "transactions".
     * @return array{0: list<Record>, 1: self}
     *
     * @throws ImportSourceChangedException When Givebutter holds fewer than it did a page ago.
     * @throws ImportSourceUnavailableException When more IDs would have to be remembered than a cursor holds.
     * @throws RuntimeException When the page is not in the order asked for, which no check here could then rely on.
     */
    public function advance(array $records, ?int $total, string $what): array
    {
        if ($total !== null && $this->total !== null && $total < $this->total) {
            throw new ImportSourceChangedException(sprintf(
                'Givebutter said it held %s %s, and then %s, so records were deleted from Givebutter while they were read.',
                number_format($this->total),
                $what,
                number_format($total),
            ));
        }

        [$fresh, $last, $ids] = $this->order === self::ANY
            ? $this->inAnyOrder($records)
            : $this->inOrderCreated($records, $what);

        return [$fresh, new self(
            order: $this->order,
            page: $this->page + 1,
            seen: $this->seen + count($fresh),
            expected: $this->expected ?? $total,
            total: $total ?? $this->total,
            last: $last,
            ids: $ids,
        )];
    }

    /**
     * Once the last page is read: refuse what may have missed a record.
     *
     * @throws ImportSourceChangedException
     */
    public function finish(string $what): void
    {
        if ($this->expected !== null && $this->seen < $this->expected) {
            throw new ImportSourceChangedException(sprintf(
                'Givebutter said it held %s %s when reading began, and %s were read, so records changed in Givebutter while they were read.',
                number_format($this->expected),
                $what,
                number_format($this->seen),
            ));
        }
    }

    /**
     * @param  list<Record>  $records
     * @return array{0: list<Record>, 1: null, 2: list<string>}
     */
    private function inAnyOrder(array $records): array
    {
        $fresh = [];
        $ids = $this->ids;
        $known = array_fill_keys($ids, true);

        foreach ($records as $record) {
            $id = $record->id('id');

            if ($id !== '' && isset($known[$id])) {
                continue;
            }

            $fresh[] = $record;

            // One with no ID, as the reference says a fund may be, cannot be told from another. What reads it decides what it is worth.
            if ($id !== '') {
                $known[$id] = true;
                $ids[] = $id;
            }
        }

        return [$fresh, null, array_slice($ids, -self::MOST_REMEMBERED)];
    }

    /**
     * @param  list<Record>  $records
     * @return array{0: list<Record>, 1: string|null, 2: list<string>}
     */
    private function inOrderCreated(array $records, string $what): array
    {
        $fresh = [];
        $last = $this->last;
        $ids = $this->ids;
        $previous = null;

        foreach ($records as $record) {
            $id = $record->id('id');
            $created = $record->moment('created_at')?->utc()->format('Y-m-d\TH:i:s.u');

            if ($id === '' || $created === null) {
                throw new RuntimeException("Givebutter gave one of its {$what} without ".($id === '' ? 'an ID.' : 'the time it was created, so DonorOS cannot read them in order.'));
            }

            // Records created together share a moment. None is earlier than the one before it.
            if ($previous !== null && $created < $previous) {
                throw new RuntimeException("Givebutter did not give its {$what} in the order asked for, so DonorOS cannot tell whether one was passed over.");
            }

            $previous = $created;

            // On an earlier page already: a record before this place was added, and the rest moved along.
            if ($last !== null && ($created < $last || ($created === $last && in_array($id, $ids, true)))) {
                continue;
            }

            $fresh[] = $record;
            $ids = $created === $last ? [...$ids, $id] : [$id];
            $last = $created;

            if (count($ids) > self::MOST_REMEMBERED) {
                throw new ImportSourceUnavailableException(sprintf(
                    'More than %s %s were created in Givebutter at the same moment, more than DonorOS can read in order.',
                    number_format(self::MOST_REMEMBERED),
                    $what,
                ));
            }
        }

        return [$fresh, $last, $ids];
    }
}
