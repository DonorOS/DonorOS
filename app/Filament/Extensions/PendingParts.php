<?php

declare(strict_types=1);

namespace App\Filament\Extensions;

use Closure;

/**
 * What extensions add to a page, not yet drawn. A page puts it among its
 * view's data, and `ExtensionParts` draws it when the page is about to
 * render: once Livewire has taken the page's layout from it, and before
 * the page's own view begins.
 */
final readonly class PendingParts
{
    /**
     * @param  Closure(): array<array-key, mixed>  $draw
     */
    public function __construct(
        public Closure $draw,
    ) {}
}
