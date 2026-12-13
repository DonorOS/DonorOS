<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use Livewire\Component;

/**
 * A section on a constituent's profile.
 */
final class SampleProfileSection extends Component
{
    public int $constituentId;

    public function render(): string
    {
        return '<div>Sample section for constituent {{ $constituentId }}</div>';
    }
}
