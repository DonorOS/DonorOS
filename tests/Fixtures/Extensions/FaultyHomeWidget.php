<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;
use RuntimeException;

/**
 * A Home widget that throws where a test tells it to: `canView`, `mount`,
 * `render`, `template`, or `action`. Anywhere else, it draws.
 */
final class FaultyHomeWidget extends Widget
{
    public static string $throwsIn = 'nowhere';

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        self::throwIn('canView');

        return true;
    }

    public function mount(): void
    {
        self::throwIn('mount');
    }

    public function render(): View
    {
        self::throwIn('render');

        return view()->file(base_path('tests/Fixtures/views/faulty-widget.blade.php'));
    }

    public function sold(): int
    {
        self::throwIn('template');

        return 7;
    }

    public function drawWinner(): void
    {
        self::throwIn('action');
    }

    private static function throwIn(string $place): void
    {
        if (self::$throwsIn === $place) {
            throw new RuntimeException('The raffle drum is empty.');
        }
    }
}
