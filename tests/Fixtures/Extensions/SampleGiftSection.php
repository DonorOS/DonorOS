<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use Livewire\Component;

/**
 * A section on a gift's page.
 */
final class SampleGiftSection extends Component
{
    public int $giftId;

    public function render(): string
    {
        return '<div>Sample section for gift {{ $giftId }}</div>';
    }
}
