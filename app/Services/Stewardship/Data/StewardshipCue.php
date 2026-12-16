<?php

declare(strict_types=1);

namespace App\Services\Stewardship\Data;

use App\Enums\StewardshipCueType;

/**
 * One cue as it stands now: how many it concerns, and the words for it.
 */
final readonly class StewardshipCue
{
    public string $key;

    public string $label;

    public string $sentence;

    public string $explanation;

    public string $clearedBy;

    public function __construct(
        public StewardshipCueType $type,
        public int $count,
    ) {
        $this->key = $type->value;
        $this->label = $type->getLabel();
        $this->sentence = $type->sentence($count);
        $this->explanation = $type->explanation();
        $this->clearedBy = $type->clearedBy();
    }
}
