<?php

declare(strict_types=1);

namespace App\Filament\Avatars;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Database\Eloquent\Model;

/**
 * Renders a record's initials as an inline SVG, so names are never sent to a
 * third-party avatar service.
 */
final class InitialsAvatarProvider implements AvatarProvider
{
    public function get(Model $record): string
    {
        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" fill="%s"/>'
            .'<text x="32" y="32" dy=".35em" text-anchor="middle" fill="#fff" '
            .'font-family="ui-sans-serif, system-ui, sans-serif" font-size="26" font-weight="500">%s</text>'
            .'</svg>',
            Color::convertToHex((string) (FilamentColor::getColor('primary')[600] ?? Color::Gray[700])),
            e($this->initials(Filament::getNameForDefaultAvatar($record))),
        );

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * The first letter of the first and last words of a name.
     */
    private function initials(string $name): string
    {
        $letters = str($name)
            ->explode(' ')
            ->map(fn (string $word): string => mb_substr((string) preg_replace('/^[^\p{L}\p{N}]+/u', '', $word), 0, 1))
            ->filter()
            ->values();

        return mb_strtoupper($letters->count() > 1
            ? $letters->first().$letters->last()
            : (string) $letters->first());
    }
}
