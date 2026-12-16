<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use Livewire\Component;
use RuntimeException;

/**
 * A profile section that throws where a test tells it to: `mount`,
 * `render`, or `template`. Anywhere else, it draws.
 */
final class FaultyProfileSection extends Component
{
    public static string $throwsIn = 'nowhere';

    public int $constituentId;

    public function mount(): void
    {
        self::throwIn('mount');
    }

    public function render(): string
    {
        self::throwIn('render');

        return '<div>Raffle entries for constituent {{ $constituentId }}: {{ $this->entries() }}</div>';
    }

    public function entries(): int
    {
        self::throwIn('template');

        return 3;
    }

    private static function throwIn(string $place): void
    {
        if (self::$throwsIn === $place) {
            throw new RuntimeException('The entry list is locked.');
        }
    }
}
