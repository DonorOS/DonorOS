<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Reading;

use Illuminate\Contracts\Cache\Repository;

/**
 * Which household each Givebutter contact is in.
 *
 * A contact does not name its household: a household lists its contacts. So
 * the households are read before the contacts, and the answer for each
 * contact is kept in the cache under a key the run's cursor holds. Nothing
 * in it is a name or a contact detail: only identifiers.
 *
 * Contacts are kept in parts, by all but the last three characters of their
 * IDs. IDs are given in order, so a page of contacts is found in a few
 * parts, however many there are in all.
 */
final class HouseholdDirectory
{
    private const string PREFIX = 'donoros-givebutter:households:';

    /**
     * How long the directory is kept, in seconds. A run that stops for longer
     * reads the households again.
     */
    private const int KEPT_FOR = 7 * 24 * 60 * 60;

    public function __construct(private readonly Repository $cache) {}

    /**
     * Begin a directory with no one in it.
     */
    public function begin(string $token): void
    {
        $this->cache->put(self::PREFIX.$token, [], self::KEPT_FOR);
    }

    /**
     * Whether the directory is still kept. The cache may have let it go.
     */
    public function isKept(string $token): bool
    {
        return is_array($this->cache->get(self::PREFIX.$token));
    }

    /**
     * Keep the household of each of these contacts.
     *
     * @param  array<int|string, string>  $households  A household's ID, by the ID of a contact in it.
     *
     * @throws DirectoryLost When the cache let go of part of it.
     */
    public function add(string $token, array $households): void
    {
        if ($households === []) {
            return;
        }

        $parts = [];

        foreach ($households as $contactId => $householdId) {
            $parts[$this->partOf((string) $contactId)][$contactId] = $householdId;
        }

        $kept = $this->parts($token);

        foreach ($this->read($token, array_values(array_intersect(array_map(strval(...), array_keys($parts)), $kept))) as $part => $entries) {
            $parts[$part] += $entries;
        }

        $values = [];

        foreach ($parts as $part => $entries) {
            $values[$this->key($token, (string) $part)] = $entries;
        }

        $this->cache->setMultiple($values, self::KEPT_FOR);

        // Named last, so that a part that is named is one that was kept.
        $this->cache->put(self::PREFIX.$token, array_values(array_unique([...$kept, ...array_map(strval(...), array_keys($parts))])), self::KEPT_FOR);
    }

    /**
     * The household of each of these contacts that is in one, by the
     * contact's ID.
     *
     * @param  list<string>  $contactIds
     * @return array<int|string, string>
     *
     * @throws DirectoryLost When the cache let go of part of it.
     */
    public function find(string $token, array $contactIds): array
    {
        $parts = array_values(array_unique(array_map($this->partOf(...), $contactIds)));
        $found = [];

        foreach ($this->read($token, array_values(array_intersect($parts, $this->parts($token)))) as $entries) {
            $found += $entries;
        }

        return array_intersect_key($found, array_flip($contactIds));
    }

    public function forget(string $token): void
    {
        foreach ($this->isKept($token) ? $this->parts($token) : [] as $part) {
            $this->cache->forget($this->key($token, $part));
        }

        $this->cache->forget(self::PREFIX.$token);
    }

    /**
     * The parts the directory has.
     *
     * @return list<string>
     *
     * @throws DirectoryLost
     */
    private function parts(string $token): array
    {
        $parts = $this->cache->get(self::PREFIX.$token);

        if (! is_array($parts)) {
            throw new DirectoryLost('The household directory is no longer kept.');
        }

        return array_values(array_filter($parts, is_string(...)));
    }

    /**
     * @param  list<string>  $parts
     * @return array<int|string, array<int|string, string>>
     *
     * @throws DirectoryLost
     */
    private function read(string $token, array $parts): array
    {
        $values = [];

        foreach ($this->cache->getMultiple(array_map(fn (string $part): string => $this->key($token, $part), $parts)) as $key => $entries) {
            $values[$key] = $entries;
        }

        $read = [];

        foreach ($parts as $part) {
            $entries = $values[$this->key($token, $part)] ?? null;

            if (! is_array($entries)) {
                throw new DirectoryLost('Part of the household directory is no longer kept.');
            }

            $read[$part] = array_filter($entries, is_string(...));
        }

        return $read;
    }

    private function partOf(string $contactId): string
    {
        return strlen($contactId) > 3 ? substr($contactId, 0, -3) : '0';
    }

    private function key(string $token, string $part): string
    {
        return self::PREFIX.$token.':'.$part;
    }
}
