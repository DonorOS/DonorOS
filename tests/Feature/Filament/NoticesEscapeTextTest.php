<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Fixtures\Filament\NoticeText;

/*
 * A notice shows its title and body as HTML. What a person typed, a donor on
 * a giving page included, is escaped before it is put into one.
 */

it('escapes every name and message it puts into a notice', function () {
    $directories = [app_path(), ...File::glob(base_path('extensions/*/src')), base_path('stubs')];

    $unescaped = collect($directories)
        ->flatMap(fn (string $directory) => File::allFiles($directory))
        ->filter(fn (SplFileInfo $file): bool => in_array($file->getExtension(), ['php', 'stub'], true))
        ->flatMap(fn (SplFileInfo $file) => array_map(
            fn (string $notice): string => str_replace(base_path().'/', '', $file->getPathname()).':'.$notice,
            NoticeText::unescapedIn($file->getContents()),
        ))
        ->values()
        ->all();

    expect($unescaped)->toBe([]);
});

it('finds a notice that shows a variable as it is', function (string $source, array $found) {
    expect(NoticeText::unescapedIn("<?php\nuse Filament\\Notifications\\Notification;\n{$source}"))->toBe($found);
})->with([
    'a name in a title' => ['Notification::make()->title("{$donor->name} added")->send();', ['3: title("{$donor->name} added")']],
    'a message in a body, on a line of its own' => ["Notification::make()\n    ->title('Saved')\n    ->body(\$exception->getMessage())\n    ->send();", ['5: body($exception->getMessage())']],
    'text escaped only in part' => ['Notification::make()->title(e($a).$b)->send();', ['3: title(e($a).$b)']],
    'an escaped name' => ['Notification::make()->title(e("{$donor->name} added"))->send();', []],
    'words with no variable' => ["Notification::make()->title('Saved')->send();", []],
    'a title that is not a notice\'s' => ['$page->title($name);', []],
]);
