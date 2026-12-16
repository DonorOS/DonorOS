<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

/**
 * What a person is told before they start an import that extensions will
 * hear of: how many records it may write, and which extensions act on each.
 */
final readonly class ImportNotice
{
    /**
     * @param  int  $records  The most records the import writes: each raises an event.
     * @param  list<string>  $extensions  The names of the enabled extensions that listen.
     */
    public function __construct(
        public int $records,
        public array $extensions,
    ) {}
}
