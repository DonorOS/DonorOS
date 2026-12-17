<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Reading;

use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use Carbon\CarbonImmutable;
use DonorOS\Bloomerang\Mapping\Record;
use RuntimeException;
use Throwable;

/**
 * Where reading one list has got, kept in the run's cursor.
 *
 * Bloomerang hands records over by position: so many are skipped, and the
 * next are taken, in the order the list allows. Constituents are read in
 * order of their IDs; transactions, notes, and interactions in the order
 * they were created, so that a record added while they are read comes at
 * the end; funds and campaigns in Bloomerang's own order, as they offer no
 * other.
 *
 * A record deleted from a page already read moves every one after it back
 * by one, so that one would be passed over. Two things show it: a record
 * read twice is dropped, and the records read are counted against how many
 * Bloomerang said it held when reading began. Fewer means one was missed,
 * and the run is read again.
 */
final readonly class ReadPosition
{
    public const string BY_ID = 'id';

    public const string BY_CREATED = 'created';

    public const string ANY = 'any';

    /**
     * The most IDs a cursor remembers: those created at one moment, or
     * every one of a list read in no order.
     */
    public const int MOST_REMEMBERED = 5000;

    /**
     * @param  string  $order  BY_ID, BY_CREATED, or ANY.
     * @param  int  $skip  How many records the pages so far have held.
     * @param  int  $seen  How many records have been read, each once.
     * @param  int|null  $expected  How many records Bloomerang said it held when reading began.
     * @param  string|null  $last  The ID, or the moment of creation, of the last record read.
     * @param  list<string>  $ids  The IDs read at that moment, or every ID read of a list in no order.
     */
    public function __construct(
        public string $order,
        public int $skip = 0,
        public int $seen = 0,
        public ?int $expected = null,
        public ?string $last = null,
        public array $ids = [],
    ) {}

    /**
     * @param  array<mixed>|null  $cursor
     */
    public static function from(string $order, ?array $cursor): self
    {
        $number = fn (string $key): ?int => is_int($cursor[$key] ?? null) ? $cursor[$key] : null;
        $ids = is_array($cursor['ids'] ?? null) ? array_values(array_filter($cursor['ids'], is_string(...))) : [];

        return new self(
            order: $order,
            skip: $number('skip') ?? 0,
            seen: $number('seen') ?? 0,
            expected: $number('expected'),
            last: is_string($cursor['last'] ?? null) ? $cursor['last'] : null,
            ids: $ids,
        );
    }

    /**
     * @return array{skip: int, seen: int, expected: int|null, last: string|null, ids: list<string>}
     */
    public function toCursor(): array
    {
        return ['skip' => $this->skip, 'seen' => $this->seen, 'expected' => $this->expected, 'last' => $this->last, 'ids' => $this->ids];
    }

    /**
     * Take a page: the records not read before, in order, and where reading
     * stands after them.
     *
     * @param  list<Record>  $records  The page, as Bloomerang gave it.
     * @param  string  $what  What the records are, in a sentence, such as "transactions".
     * @return array{0: list<Record>, 1: self}
     *
     * @throws RuntimeException When the page is not in the order asked for, which no check here could then rely on.
     * @throws ImportSourceUnavailableException When more IDs would have to be remembered than a cursor holds.
     */
    public function advance(array $records, ?int $total, string $what): array
    {
        $fresh = [];
        $last = $this->last;
        $ids = $this->ids;
        $previous = null;

        foreach ($records as $record) {
            $id = $record->id('Id');

            if ($id === '') {
                throw new RuntimeException("Bloomerang gave one of its {$what} without an ID.");
            }

            $key = $this->keyOf($record, $id, $what);

            // IDs never repeat. Moments may: records created together share one.
            if ($previous !== null && $key !== null && $this->compare($key, $previous) < ($this->order === self::BY_ID ? 1 : 0)) {
                throw new RuntimeException("Bloomerang did not give its {$what} in the order asked for, so DonorOS cannot tell whether one was passed over.");
            }

            $previous = $key;

            if ($this->wasRead($key, $id, $last, $ids)) {
                continue;
            }

            $fresh[] = $record;

            if ($this->order === self::BY_ID) {
                $last = $id;
            } elseif ($this->order === self::ANY) {
                $ids[] = $id;
            } else {
                $ids = $key === $last ? [...$ids, $id] : [$id];
                $last = $key;
            }

            if (count($ids) > self::MOST_REMEMBERED) {
                throw new ImportSourceUnavailableException($this->order === self::ANY
                    ? sprintf('Bloomerang holds more than %s %s, more than DonorOS can read in the order Bloomerang gives them.', number_format(self::MOST_REMEMBERED), $what)
                    : sprintf('More than %s %s were created in Bloomerang at the same moment, more than DonorOS can read in order.', number_format(self::MOST_REMEMBERED), $what));
            }
        }

        return [$fresh, new self(
            order: $this->order,
            skip: $this->skip + count($records),
            seen: $this->seen + count($fresh),
            expected: $this->expected ?? $total,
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
                'Bloomerang said it held %s %s when reading began, and %s were read, so records changed in Bloomerang while they were read.',
                number_format($this->expected),
                $what,
                number_format($this->seen),
            ));
        }
    }

    /**
     * Where a record falls in the order: its ID, or the moment it was
     * created as UTC with microseconds. Null for a list in no order.
     */
    private function keyOf(Record $record, string $id, string $what): ?string
    {
        if ($this->order === self::ANY) {
            return null;
        }

        if ($this->order === self::BY_ID) {
            return $id;
        }

        $created = $record->record('AuditTrail')?->text('CreatedDate') ?? '';

        if ($created !== '') {
            try {
                return CarbonImmutable::parse($created)->utc()->format('Y-m-d\TH:i:s.u');
            } catch (Throwable) {
                // Not a moment: refused below.
            }
        }

        throw new RuntimeException("Bloomerang gave one of its {$what} without the time it was created, so DonorOS cannot read them in order.");
    }

    /**
     * @param  list<string>  $ids
     */
    private function wasRead(?string $key, string $id, ?string $last, array $ids): bool
    {
        return match ($this->order) {
            self::ANY => in_array($id, $ids, true),
            // On an earlier page already: a record before this place was added, and the rest moved along.
            self::BY_ID => $last !== null && $key !== null && $this->compare($key, $last) <= 0,
            default => $last !== null && $key !== null && ($this->compare($key, $last) < 0 || ($key === $last && in_array($id, $ids, true))),
        };
    }

    /**
     * Compare two keys of this order: IDs as numbers, moments as text.
     */
    private function compare(string $key, string $other): int
    {
        return $this->order === self::BY_ID ? ((int) $key <=> (int) $other) : strcmp($key, $other);
    }
}
