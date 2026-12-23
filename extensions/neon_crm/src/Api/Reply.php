<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Api;

use DonorOS\NeonCrm\Mapping\Record;
use RuntimeException;

/**
 * What Neon CRM answered one request with, read as the shape its reference
 * gives: a record, a list of them, or a page of a list. An answer of any
 * other shape is refused, and nothing of it is repeated.
 */
final readonly class Reply
{
    /**
     * @param  string  $asked  The request, as READS names it.
     * @param  array<mixed>  $body
     */
    public function __construct(
        public string $asked,
        private int $status,
        private array $body,
    ) {}

    /**
     * Whether Neon CRM has no such record.
     */
    public function isGone(): bool
    {
        return $this->status === 404;
    }

    /**
     * Whether the account asked for was merged into another, which Neon CRM
     * answered with in its place.
     */
    public function isMerged(): bool
    {
        return $this->status === 222;
    }

    public function record(): Record
    {
        return array_is_list($this->body) && $this->body !== [] ? throw self::unreadable($this->asked) : new Record($this->body);
    }

    /**
     * @return list<Record>
     */
    public function records(): array
    {
        return $this->all($this->body);
    }

    /**
     * A page of a list that says how many records and pages it has.
     *
     * @param  string  $key  Where the page's records are.
     */
    public function listing(string $key): Listing
    {
        $pagination = (new Record($this->body))->record('pagination');
        $total = $pagination?->id('totalResults') ?? '';
        $pages = $pagination?->id('totalPages') ?? '';

        // Without these DonorOS could not tell whether it has read a list to its end.
        if ($total === '' || ($total !== '0' && (int) $pages === 0)) {
            throw self::unreadable($this->asked);
        }

        // A list with nothing in it may come without one.
        $records = $this->body[$key] ?? ($total === '0' ? [] : null);

        return new Listing($this->all($records), (int) $total, (int) $pages);
    }

    public static function unreadable(string $asked): RuntimeException
    {
        return new RuntimeException("Neon CRM answered [{$asked}] with something other than the records it was asked for.");
    }

    /**
     * @return list<Record>
     */
    private function all(mixed $records): array
    {
        if (! is_array($records) || ! array_is_list($records) || ! array_all($records, fn (mixed $record): bool => is_array($record))) {
            throw self::unreadable($this->asked);
        }

        return array_map(fn (mixed $record): Record => new Record((array) $record), $records);
    }
}
