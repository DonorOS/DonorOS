<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Reading;

use App\Exceptions\ImportSourceChangedException;
use DonorOS\Virtuous\Mapping\Record;
use RuntimeException;

/**
 * Where reading one kind of record has got, kept in the run's cursor.
 *
 * Virtuous hands records over by position: so many are skipped, and the
 * next are taken, in order of their IDs. A record added while they are
 * read has a higher ID, and comes at the end. A record deleted from a page
 * already read moves every one after it back by one, so that one would be
 * passed over. Two things show it: a record read twice is dropped, and the
 * records read are counted against how many Virtuous said it held when
 * reading began. Fewer means one was missed, and the run is read again.
 */
final readonly class ReadPosition
{
    /**
     * @param  int  $skip  How many records the pages so far have held.
     * @param  int  $seen  How many records have been read, each once.
     * @param  int|null  $expected  How many records Virtuous said it held when reading began.
     * @param  int|null  $last  The ID of the last record read.
     */
    public function __construct(
        public int $skip = 0,
        public int $seen = 0,
        public ?int $expected = null,
        public ?int $last = null,
    ) {}

    /**
     * @param  array<mixed>|null  $cursor
     */
    public static function from(?array $cursor): self
    {
        $value = fn (string $key): ?int => is_int($cursor[$key] ?? null) ? $cursor[$key] : null;

        return new self($value('skip') ?? 0, $value('seen') ?? 0, $value('expected'), $value('last'));
    }

    /**
     * @return array{skip: int, seen: int, expected: int|null, last: int|null}
     */
    public function toCursor(): array
    {
        return ['skip' => $this->skip, 'seen' => $this->seen, 'expected' => $this->expected, 'last' => $this->last];
    }

    /**
     * Take a page: the records not read before, in order, and where reading
     * stands after them.
     *
     * @param  list<Record>  $records  The page, as Virtuous gave it.
     * @param  string  $idKey  The field that holds a record's ID.
     * @return array{0: list<Record>, 1: self}
     *
     * @throws RuntimeException When the page is not in order of its IDs, which no check here could then rely on.
     */
    public function advance(array $records, ?int $total, string $idKey): array
    {
        $fresh = [];
        $last = $this->last;
        $previous = null;

        foreach ($records as $record) {
            $id = $record->id($idKey);

            if ($id === '' || ($previous !== null && (int) $id <= $previous)) {
                throw new RuntimeException('Virtuous did not give its records in order of their IDs, so DonorOS cannot tell whether one was passed over.');
            }

            $previous = (int) $id;

            // On an earlier page already: a record before this place was added, and the rest moved along.
            if ($last !== null && (int) $id <= $last) {
                continue;
            }

            $fresh[] = $record;
            $last = (int) $id;
        }

        return [$fresh, new self(
            skip: $this->skip + count($records),
            seen: $this->seen + count($fresh),
            expected: $this->expected ?? $total,
            last: $last,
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
                'Virtuous said it held %s %s when reading began, and %s were read, so records changed in Virtuous while they were read.',
                number_format($this->expected),
                $what,
                number_format($this->seen),
            ));
        }
    }
}
