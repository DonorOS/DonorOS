<?php

declare(strict_types=1);

use App\Services\Export\CsvExportService;

/**
 * The body of a streamed download.
 */
function csvOf(array $headings, iterable $rows): string
{
    ob_start();
    app(CsvExportService::class)->download('export.csv', $headings, $rows)->sendContent();

    return (string) ob_get_clean();
}

it('streams the headings and rows as CSV', function () {
    $csv = csvOf(['Donor', 'Amount', 'Email'], [
        ['Ada Lovelace', '1250.00', 'ada@example.org'],
        ['Smith, John "Jack"', '40.00', null],
    ]);

    expect($csv)->toBe(
        "Donor,Amount,Email\n"
        ."\"Ada Lovelace\",1250.00,ada@example.org\n"
        ."\"Smith, John \"\"Jack\"\"\",40.00,\n",
    );
});

it('names the file and marks it as CSV', function () {
    $response = app(CsvExportService::class)->download('lybunt-2026-12-12.csv', ['Donor'], []);

    expect($response->headers->get('content-disposition'))->toContain('lybunt-2026-12-12.csv')
        ->and($response->headers->get('content-type'))->toBe('text/csv; charset=UTF-8');
});

it('keeps text that looks like a formula from running in a spreadsheet', function (string $value, string $written) {
    expect(csvOf(['Value'], [[$value]]))->toBe("Value\n{$written}\n");
})->with([
    'an equals sign' => ['=HYPERLINK("http://example.test")', '"\'=HYPERLINK(""http://example.test"")"'],
    'a plus sign' => ['+1 (503) 555-0100', '"\'+1 (503) 555-0100"'],
    'an at sign' => ['@SUM(A1:A9)', "'@SUM(A1:A9)"],
    'a minus sign before text' => ['-cmd', "'-cmd"],
]);

it('writes a heading that looks like a formula as text too', function () {
    expect(csvOf(['=HYPERLINK("http://example.test")', 'Donor'], [['x', 'Ada']]))
        ->toBe("\"'=HYPERLINK(\"\"http://example.test\"\")\",Donor\nx,Ada\n");
});

it('leaves numbers alone, negative ones included', function () {
    expect(csvOf(['Amount'], [['-40.00'], [-5], ['1250.00']]))->toBe("Amount\n-40.00\n-5\n1250.00\n");
});

it('writes booleans as words and null as an empty cell', function () {
    expect(csvOf(['A', 'B', 'C'], [[true, false, null]]))->toBe("A,B,C\nYes,No,\n");
});

it('gives a long export more time than a request has, and never less', function (string $limit, string $expected) {
    $before = (string) ini_get('max_execution_time');
    ini_set('max_execution_time', $limit);

    try {
        ob_start();
        app(CsvExportService::class)->download('export.csv', ['Donor'], [['Ada Lovelace']], CsvExportService::LONG_EXPORT_SECONDS)->sendContent();
        ob_end_clean();

        expect(ini_get('max_execution_time'))->toBe($expected);
    } finally {
        set_time_limit((int) $before);
    }
})->with([
    'a request\'s usual limit' => ['99', '900'],
    'a longer limit' => ['3600', '3600'],
    'no limit' => ['0', '0'],
]);

it('leaves the time a request has alone for an export that did not ask for more', function () {
    $before = (string) ini_get('max_execution_time');
    ini_set('max_execution_time', '99');

    try {
        csvOf(['Donor'], [['Ada Lovelace']]);

        expect(ini_get('max_execution_time'))->toBe('99');
    } finally {
        set_time_limit((int) $before);
    }
});
