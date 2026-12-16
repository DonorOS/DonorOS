<?php

declare(strict_types=1);

namespace App\Contracts\Imports;

use App\Enums\ImportType;

/**
 * A source whose system also exports files. It names the columns of those
 * files, so that one exported by hand and uploaded is matched to fields
 * without a person choosing each.
 */
interface ProvidesHeaderPresets
{
    /**
     * The column headers its exports use for a kind of record, under the
     * key of the field each holds.
     *
     * @return array<string, list<string>>
     */
    public function headerPresets(ImportType $type): array;
}
