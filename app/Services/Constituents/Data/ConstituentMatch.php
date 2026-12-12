<?php

declare(strict_types=1);

namespace App\Services\Constituents\Data;

/**
 * A constituent found by a lookup, with enough beside the name to tell two
 * people apart.
 */
final readonly class ConstituentMatch
{
    /**
     * @param  string|null  $detail  The household and email address, where there are any.
     */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $detail,
    ) {}
}
