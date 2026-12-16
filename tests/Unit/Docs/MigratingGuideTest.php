<?php

declare(strict_types=1);

use App\Enums\ImportType;
use App\Services\Imports\CsvFileReader;
use App\Services\Imports\GiftRowParts;

/*
 * docs/migrating.md is what someone reads before they bring their records
 * over. These keep what it promises to what an import does.
 */

function migratingGuide(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/docs/migrating.md');
}

/**
 * One section of the guide, or of a section of it: from its heading to
 * the next of the same level.
 */
function migratingGuideSection(string $heading, ?string $within = null): string
{
    $guide = $within ?? migratingGuide();
    $start = strpos($guide, "\n{$heading}\n");

    if ($start === false) {
        return '';
    }

    $level = strspn($heading, '#');
    $rest = substr($guide, $start + 1 + strlen($heading));
    $end = preg_match('/^#{1,'.$level.'} /m', $rest, $next, PREG_OFFSET_CAPTURE) === 1 ? $next[0][1] : strlen($rest);

    return substr($rest, 0, $end);
}

/**
 * The keys in the first cell of each row of a table of fields.
 *
 * @return list<string>
 */
function fieldKeysInGuide(string $kind): array
{
    // "What is brought over" has a heading for gifts as well.
    preg_match_all('/^\| ((?:`[a-z0-9_]+`(?:, )?)+) \|/m', migratingGuideSection("### {$kind}", migratingGuideSection('## The fields')), $rows);
    preg_match_all('/`([a-z0-9_]+)`/', implode(' ', $rows[1]), $keys);

    sort($keys[1]);

    return $keys[1];
}

it('lists every field an import reads by its key, and no other', function (ImportType $type, string $heading) {
    $promised = (require dirname(__DIR__, 3).'/tests/Fixtures/Extensions/import-field-keys.php')[$type->value];
    sort($promised);

    expect(fieldKeysInGuide($heading))->toBe($promised);
})->with([
    'funds' => [ImportType::Funds, 'Funds'],
    'campaigns' => [ImportType::Campaigns, 'Campaigns'],
    'constituents' => [ImportType::Constituents, 'Constituents'],
    'gifts' => [ImportType::Gifts, 'Gifts'],
    'notes' => [ImportType::Notes, 'Notes'],
]);

it('has a table of fields for every kind of record an import takes', function () {
    preg_match_all('/^### /m', migratingGuideSection('## The fields'), $tables);

    expect($tables[0])->toHaveCount(count(ImportType::cases()));
});

it('gives the kinds of record in the order they are imported', function () {
    preg_match_all('/^\d+\. (.+)$/m', migratingGuideSection('## The order'), $steps);

    expect($steps[1])->toBe(array_map(fn (ImportType $type): string => $type->getLabel(), ImportType::cases()));
});

it('gives the limits an import keeps', function () {
    expect(migratingGuide())
        ->toContain(sprintf('up to %d MB and %s rows', intdiv(CsvFileReader::MAX_BYTES, 1024 * 1024), number_format(CsvFileReader::MAX_ROWS)))
        ->toContain('at most '.GiftRowParts::MOST.' rows');
});

it('points at pages and sections that exist', function () {
    preg_match_all('/\]\(([a-z0-9\/._-]+\.md)(?:#([a-z0-9-]+))?\)/', migratingGuide(), $links, PREG_SET_ORDER);

    expect($links)->not->toBeEmpty();

    foreach ($links as $link) {
        $path = dirname(__DIR__, 3).'/docs/'.$link[1];

        expect(is_file($path))->toBeTrue("docs/{$link[1]} does not exist.");

        if (isset($link[2])) {
            preg_match_all('/^#{1,6} (.+)$/m', (string) file_get_contents($path), $headings);
            $anchors = array_map(fn (string $heading): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($heading)), '-'), $headings[1]);

            expect($anchors)->toContain($link[2]);
        }
    }
});
