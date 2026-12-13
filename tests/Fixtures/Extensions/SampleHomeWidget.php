<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Enums\Ability;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

/**
 * A Home widget for those who work with gifts.
 */
final class SampleHomeWidget extends Widget
{
    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return Gate::allows(Ability::ManageGifts);
    }

    public function render(): View
    {
        return view()->file(base_path('tests/Fixtures/views/sample-widget.blade.php'));
    }
}
