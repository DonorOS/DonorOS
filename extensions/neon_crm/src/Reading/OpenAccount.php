<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use App\Exceptions\ImportSourceChangedException;
use DonorOS\NeonCrm\Api\Listing;
use DonorOS\NeonCrm\Mapping\Record;
use RuntimeException;

/**
 * Where reading one account's pledges and donations has got.
 *
 * Neon CRM hands each list over by page number and offers no other way. A
 * donation deleted from a page already read would move the next one out of
 * sight, so each is counted once, and the count is compared with how many
 * Neon CRM says the account has. Fewer means one was passed over.
 *
 * An account may have more donations than one page of a migration has time
 * for, so this is kept in the run's cursor when a page ends in the middle
 * of one.
 */
final class OpenAccount
{
    public const string PLEDGES = 'pledges';

    public const string DONATIONS = 'donations';

    /**
     * @param  self::PLEDGES|self::DONATIONS  $list  The list being read.
     * @param  int  $page  The next page of it, counted from 0.
     * @param  int|null  $pages  How many pages it has, once one was read.
     * @param  int  $expected  The most records Neon CRM has said it holds.
     * @param  array<string, true>  $read  The ID of each record read from it.
     * @param  array<string, true>  $pledged  The ID of each pledge of the account, and of each payment toward one.
     */
    private function __construct(
        public readonly string $id,
        public private(set) string $list = self::PLEDGES,
        public private(set) int $page = 0,
        public private(set) ?int $pages = null,
        private int $expected = 0,
        private array $read = [],
        private array $pledged = [],
    ) {}

    public static function at(string $id): self
    {
        return new self($id);
    }

    /**
     * @param  array<mixed>  $cursor
     */
    public static function from(array $cursor): ?self
    {
        $number = fn (string $key): ?int => is_int($cursor[$key] ?? null) ? $cursor[$key] : null;

        return is_string($cursor['id'] ?? null)
            ? new self(
                id: $cursor['id'],
                list: ($cursor['list'] ?? null) === self::DONATIONS ? self::DONATIONS : self::PLEDGES,
                page: $number('page') ?? 0,
                pages: $number('pages'),
                expected: $number('expected') ?? 0,
                read: self::asKeys($cursor['read'] ?? null),
                pledged: self::asKeys($cursor['pledged'] ?? null),
            )
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toCursor(): array
    {
        return [
            'id' => $this->id,
            'list' => $this->list,
            'page' => $this->page,
            'pages' => $this->pages,
            'expected' => $this->expected,
            'read' => array_map(strval(...), array_keys($this->read)),
            'pledged' => array_map(strval(...), array_keys($this->pledged)),
        ];
    }

    /**
     * Take the next page of the list.
     *
     * @return list<Record> The records on it that were not read before.
     */
    public function take(Listing $listing): array
    {
        $this->page++;
        $this->pages = $listing->pages;
        $this->expected = max($this->expected, $listing->total);
        $fresh = [];

        foreach ($listing->records as $record) {
            $id = $record->id('id');

            if ($id === '') {
                throw new RuntimeException("Neon CRM gave one of an account's {$this->list} without an ID.");
            }

            if (! isset($this->read[$id])) {
                $this->read[$id] = true;
                $fresh[] = $record;
            }
        }

        return $fresh;
    }

    public function isAtItsEnd(): bool
    {
        return $this->pages !== null && $this->page >= $this->pages;
    }

    /**
     * Go on from the pledges to the donations.
     *
     * @throws ImportSourceChangedException
     */
    public function turnToDonations(): void
    {
        $this->finish();
        $this->list = self::DONATIONS;
        $this->page = 0;
        $this->pages = null;
        $this->expected = 0;
        $this->read = [];
    }

    /**
     * Refuse what may have missed a record.
     *
     * @throws ImportSourceChangedException
     */
    public function finish(): void
    {
        if (count($this->read) < $this->expected) {
            throw new ImportSourceChangedException(sprintf(
                'Neon CRM said an account has %s %s, and %s were read, so they changed in Neon CRM while they were read.',
                number_format($this->expected),
                $this->list,
                number_format(count($this->read)),
            ));
        }
    }

    public function rememberPledged(string $id): void
    {
        $this->pledged[$id] = true;
    }

    /**
     * Whether this is a pledge or a payment toward one. Neon CRM keeps them
     * with its donations, and one must not become a second gift.
     */
    public function isPledged(string $id): bool
    {
        return isset($this->pledged[$id]);
    }

    /**
     * @return array<string, true>
     */
    private static function asKeys(mixed $ids): array
    {
        return is_array($ids) ? array_fill_keys(array_filter($ids, is_string(...)), true) : [];
    }
}
