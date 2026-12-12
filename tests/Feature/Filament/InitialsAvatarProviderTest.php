<?php

declare(strict_types=1);

use App\Filament\Avatars\InitialsAvatarProvider;
use App\Models\User;

function avatarSvg(string $name): string
{
    $uri = (new InitialsAvatarProvider)->get(User::factory()->make(['name' => $name]));

    expect($uri)->toStartWith('data:image/svg+xml;base64,');

    return (string) base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
}

it('renders initials as an inline data URI', function (string $name, string $initials) {
    expect(avatarSvg($name))->toContain(">{$initials}</text>");
})->with([
    'two names' => ['Ada Lovelace', 'AL'],
    'one name' => ['Ada', 'A'],
    'three names' => ['Mary Ann Evans', 'ME'],
    'lower case' => ['ada lovelace', 'AL'],
    'leading punctuation' => ['[System] Admin', 'SA'],
    'non-latin' => ['Émile Zola', 'ÉZ'],
]);
