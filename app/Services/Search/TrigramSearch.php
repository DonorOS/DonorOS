<?php

declare(strict_types=1);

namespace App\Services\Search;

/**
 * What the trigram indexes behind search can find.
 *
 * PostgreSQL's trigram indexes work from runs of three characters, so a
 * shorter text is compared with every row, whatever the query's shape. A
 * search asks here whether to gather what a word names through the
 * indexes, or to ask the word of each row as a list is read.
 */
final class TrigramSearch
{
    /**
     * The shortest text an index finds.
     */
    public const int SHORTEST = 3;

    /**
     * Whether the text is too short for an index to find it.
     */
    public static function isTooShortFor(string $text): bool
    {
        return mb_strlen(trim($text)) < self::SHORTEST;
    }
}
