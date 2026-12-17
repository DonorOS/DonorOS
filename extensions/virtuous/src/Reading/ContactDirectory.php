<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Reading;

use DonorOS\Virtuous\Mapping\ContactRows;
use DonorOS\Virtuous\Mapping\Record;
use Illuminate\Contracts\Cache\Repository;

/**
 * Whom a Virtuous contact's gifts and notes go to in DonorOS.
 *
 * A gift or a note in Virtuous names a contact, and in DonorOS it belongs
 * to one constituent. An organization's go to the organization. A
 * household's go to the person a gift names, or to the household's
 * primary person. The answer for each contact is read from Virtuous's
 * contacts before the gifts or notes, a page at a time, and kept in the
 * cache under a key the run's cursor holds. Nothing in it is a contact
 * detail: only identifiers.
 */
final class ContactDirectory
{
    private const string PREFIX = 'donoros-virtuous:directory:';

    /**
     * How long the directory is kept, in seconds. A run that stops for longer
     * reads it again.
     */
    private const int KEPT_FOR = 7 * 24 * 60 * 60;

    /**
     * The parts read in this request, by their directory and their number.
     *
     * @var array<string, array<int, array<string, string>>>
     */
    private array $chunks = [];

    /**
     * @var array<string, list<array{0: int, 1: int}>|null>
     */
    private array $bounds = [];

    public function __construct(private readonly Repository $cache) {}

    /**
     * Keep a page of contacts, in order of their IDs.
     *
     * @param  list<Record>  $contacts
     */
    public function add(string $token, array $contacts): void
    {
        $entries = [];

        foreach ($contacts as $contact) {
            $id = $contact->id('id');
            $whom = ContactRows::recipient($contact);

            if ($id !== '' && $whom !== null) {
                $entries[$id] = $whom;
            }
        }

        if ($entries === []) {
            return;
        }

        $ids = array_map(intval(...), array_keys($entries));
        $bounds = $this->boundsOf($token) ?? [];
        $bounds[] = [min($ids), max($ids)];

        $this->cache->put(self::PREFIX.$token.':'.(count($bounds) - 1), $entries, self::KEPT_FOR);
        $this->cache->put(self::PREFIX.$token.':bounds', $bounds, self::KEPT_FOR);
        $this->bounds[$token] = $bounds;
    }

    /**
     * Begin a directory with nothing in it.
     */
    public function begin(string $token): void
    {
        $this->cache->put(self::PREFIX.$token.':bounds', [], self::KEPT_FOR);
        $this->bounds[$token] = [];
    }

    /**
     * Whether the directory is still kept. The cache may have let it go.
     */
    public function isKept(string $token): bool
    {
        return $this->boundsOf($token) !== null;
    }

    /**
     * The legacy ID a contact's records go to: `C-` and the contact's ID for
     * an organization, and `I-` and an individual's ID for a household.
     * Null for a contact the directory does not hold.
     *
     * @throws DirectoryLost When the cache let go of the part that would hold it.
     */
    public function find(string $token, string $contactId): ?string
    {
        $bounds = $this->boundsOf($token) ?? [];
        $id = (int) $contactId;

        foreach ($bounds as $number => [$first, $last]) {
            if ($id < $first || $id > $last) {
                continue;
            }

            $chunk = $this->chunks[$token][$number] ??= $this->chunk($token, $number);

            if (isset($chunk[$contactId])) {
                return $chunk[$contactId];
            }
        }

        return null;
    }

    public function forget(string $token): void
    {
        foreach (array_keys($this->boundsOf($token) ?? []) as $number) {
            $this->cache->forget(self::PREFIX.$token.':'.$number);
        }

        $this->cache->forget(self::PREFIX.$token.':bounds');
        $this->bounds[$token] = null;
        unset($this->chunks[$token]);
    }

    /**
     * @return array<string, string>
     *
     * @throws DirectoryLost
     */
    private function chunk(string $token, int $number): array
    {
        $chunk = $this->cache->get(self::PREFIX.$token.':'.$number);

        if (! is_array($chunk)) {
            throw new DirectoryLost("Part {$number} of the contact directory is no longer kept.");
        }

        $entries = [];

        foreach ($chunk as $id => $whom) {
            if (is_string($whom)) {
                $entries[(string) $id] = $whom;
            }
        }

        return $entries;
    }

    /**
     * @return list<array{0: int, 1: int}>|null
     */
    private function boundsOf(string $token): ?array
    {
        if (array_key_exists($token, $this->bounds)) {
            return $this->bounds[$token];
        }

        $kept = $this->cache->get(self::PREFIX.$token.':bounds');

        if (! is_array($kept)) {
            return $this->bounds[$token] = null;
        }

        $bounds = [];

        foreach ($kept as $pair) {
            if (is_array($pair) && is_int($pair[0] ?? null) && is_int($pair[1] ?? null)) {
                $bounds[] = [$pair[0], $pair[1]];
            }
        }

        return $this->bounds[$token] = $bounds;
    }
}
