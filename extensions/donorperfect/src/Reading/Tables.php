<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Reading;

use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\DonorPerfect\Mapping\Record;

/**
 * DonorPerfect's tables, as far as a migration reads them. They are read
 * over the API, or from the files DonorPerfect exports, and hold the same
 * records under the same names either way.
 *
 * Donors, gifts, and contacts are read in order of their IDs, from the ID
 * after the last one read. A record added or deleted while they are read
 * moves none of the others.
 */
interface Tables
{
    /**
     * What is being read, in a sentence for the person who set it up.
     *
     * @throws ImportSourceUnavailableException
     */
    public function describe(): string;

    /**
     * Every code of a field, such as GL_CODE, in order. For GL_CODE that
     * is also each code a gift still names after it was taken off the list.
     *
     * @return list<Record>
     *
     * @throws ImportSourceUnavailableException
     */
    public function codes(string $field): array;

    /**
     * Each campaign and solicitation that gifts name together, once. Either
     * may be blank, and never both.
     *
     * @return list<array{campaign: string, solicitation: string}>
     *
     * @throws ImportSourceUnavailableException
     */
    public function pairs(): array;

    /**
     * @param  array<mixed>|null  $cursor
     *
     * @throws ImportSourceUnavailableException
     * @throws ImportSourceChangedException
     */
    public function donors(?array $cursor, int $limit): Page;

    /**
     * Every line of the gift table, of whatever record type.
     *
     * @param  array<mixed>|null  $cursor
     *
     * @throws ImportSourceUnavailableException
     * @throws ImportSourceChangedException
     */
    public function gifts(?array $cursor, int $limit): Page;

    /**
     * The soft credits linked to these gifts.
     *
     * @param  list<string>  $giftIds
     * @return list<Record>
     *
     * @throws ImportSourceUnavailableException
     */
    public function softCredits(array $giftIds): array;

    /**
     * The lines of the gift table with these IDs, whatever they are: the
     * main gift that a part of a split gift names, the gift that a soft
     * credit names, or the gift that an adjusted one stands in place of.
     *
     * @param  list<string>  $giftIds
     * @return list<Record>
     *
     * @throws ImportSourceUnavailableException
     */
    public function giftsNamed(array $giftIds): array;

    /**
     * @param  array<mixed>|null  $cursor
     *
     * @throws ImportSourceUnavailableException
     * @throws ImportSourceChangedException
     */
    public function contacts(?array $cursor, int $limit): Page;
}
