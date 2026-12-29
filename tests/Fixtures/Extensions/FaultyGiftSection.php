<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use Livewire\Component;
use RuntimeException;

/**
 * A section on a gift's page that throws where it is told to: `mount`,
 * `render`, or `template`. Anywhere else, it draws.
 */
final class FaultyGiftSection extends Component
{
    public static string $throwsIn = 'nowhere';

    public int $giftId;

    public function mount(): void
    {
        self::throwIn('mount');
    }

    public function render(): string
    {
        self::throwIn('render');

        return '<div>Raffle tickets for gift {{ $giftId }}: {{ $this->tickets() }}</div>';
    }

    public function tickets(): int
    {
        self::throwIn('template');

        return 5;
    }

    private static function throwIn(string $place): void
    {
        if (self::$throwsIn === $place) {
            throw new RuntimeException('The ticket roll is locked.');
        }
    }
}
