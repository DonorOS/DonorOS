<?php

declare(strict_types=1);

use App\Exceptions\InvariantViolationException;
use App\Services\Imports\CsvFileReader;

it('reads a header and the rows below it, under the numbers a spreadsheet shows', function () {
    $file = (new CsvFileReader)->read("First Name,Last Name,Email\nAda,Lovelace,ada@example.org\nGrace,Hopper,grace@example.org\n");

    expect($file->headers)->toBe(['First Name', 'Last Name', 'Email'])
        ->and($file->rows)->toBe([
            2 => ['Ada', 'Lovelace', 'ada@example.org'],
            3 => ['Grace', 'Hopper', 'grace@example.org'],
        ]);
});

it('reads a file however it was saved', function (string $contents) {
    $file = (new CsvFileReader)->read($contents);

    expect($file->headers)->toBe(['Name', 'City'])
        ->and($file->rows)->toBe([2 => ['Zoë Müller', 'Zürich'], 3 => ['Ada', 'London']]);
})->with([
    'UTF-8' => ["Name,City\nZoë Müller,Zürich\nAda,London\n"],
    'UTF-8 with a byte order mark' => ["\xEF\xBB\xBFName,City\nZoë Müller,Zürich\nAda,London\n"],
    'Windows line endings' => ["Name,City\r\nZoë Müller,Zürich\r\nAda,London\r\n"],
    'classic Mac line endings' => ["Name,City\rZoë Müller,Zürich\rAda,London"],
    'Windows-1252' => [mb_convert_encoding("Name,City\nZoë Müller,Zürich\nAda,London\n", 'Windows-1252', 'UTF-8')],
    'UTF-16 little endian' => ["\xFF\xFE".mb_convert_encoding("Name\tCity\nZoë Müller\tZürich\nAda\tLondon\n", 'UTF-16LE', 'UTF-8')],
    'UTF-16 big endian' => ["\xFE\xFF".mb_convert_encoding("Name,City\nZoë Müller,Zürich\nAda,London\n", 'UTF-16BE', 'UTF-8')],
    'semicolons' => ["Name;City\nZoë Müller;Zürich\nAda;London\n"],
    'tabs' => ["Name\tCity\nZoë Müller\tZürich\nAda\tLondon\n"],
    'stray spaces of every kind' => ["  Name ,\u{00A0}City\u{00A0}\n Zoë   Müller , Zürich\u{200B}\n\tAda\t, London \n"],
    'quoted values' => ["\"Name\",\"City\"\n\"Zoë Müller\",\"Zürich\"\n\"Ada\",\"London\"\n"],
    'values wrapped to stay text' => ["Name,City\n=\"Zoë Müller\",Zürich\nAda,London\n"],
]);

it('takes off the apostrophe an export puts before text that starts like a formula', function () {
    $file = (new CsvFileReader)->read("Name,Phone,Amount,Note\nAda,'+1 541 555 0101,'-50,'=SUM(A1)\nO'Brien,'555,-50,it's fine\n");

    expect($file->rows)->toBe([
        2 => ['Ada', '+1 541 555 0101', '-50', '=SUM(A1)'],
        3 => ["O'Brien", "'555", '-50', "it's fine"],
    ]);
});

it('keeps commas, quotation marks, and line breaks that are inside quotation marks', function () {
    $file = (new CsvFileReader)->read("Name,Address,Note\n\"Lovelace, Ada\",\"12 Analytical Way\nFlat 2\",\"Said \"\"hello\"\"\"\nGrace,1 Navy Yard,\n");

    expect($file->rows)->toBe([
        2 => ['Lovelace, Ada', '12 Analytical Way Flat 2', 'Said "hello"'],
        3 => ['Grace', '1 Navy Yard', ''],
    ]);
});

it('passes over blank rows, and keeps the row numbers of the rest', function () {
    $file = (new CsvFileReader)->read("Name,City\n\nAda,London\n,,\n   ,  \nGrace,Arlington\n\n");

    expect($file->rows)->toBe([3 => ['Ada', 'London'], 6 => ['Grace', 'Arlington']]);
});

it('fills a short row with blanks, and keeps what a long row has past the last column', function () {
    $file = (new CsvFileReader)->read("Name,City,State\nAda\nGrace,Arlington,VA,extra\n");

    expect($file->rows)->toBe([2 => ['Ada', '', ''], 3 => ['Grace', 'Arlington', 'VA', 'extra']]);
});

it('names a column that has no header, and drops empty columns at the end', function () {
    $file = (new CsvFileReader)->read("Name,,City,,\nAda,x,London,,\n");

    expect($file->headers)->toBe(['Name', 'Column B', 'City']);
});

it('says plainly why a file cannot be read', function (string $contents, string $reason) {
    expect(fn () => (new CsvFileReader)->read($contents))->toThrow(InvariantViolationException::class, $reason);
})->with([
    'nothing' => ['', 'This file is empty.'],
    'only spaces' => [" \n\n  ", 'This file is empty.'],
    'only a header' => ["Name,City\n", 'This file has a header row and nothing below it.'],
    'a workbook' => ["PK\x03\x04\x14\x00\x06\x00", 'This looks like a spreadsheet workbook.'],
    'an older workbook' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 'This looks like a spreadsheet workbook.'],
    'something that is not text' => ["Name,City\nAda\0\0,London\n", 'This file is not a CSV file.'],
    'more than 10 MB' => [str_repeat('a', CsvFileReader::MAX_BYTES + 1), 'This file is larger than 10 MB.'],
    'more columns than any export has' => [implode(',', array_map(fn (int $number): string => "Column {$number}", range(1, CsvFileReader::MAX_COLUMNS + 1)))."\nAda\n", 'This file has 501 columns. Import up to 500'],
    'more rows than one import takes' => ["Name\n".str_repeat("Ada\n", CsvFileReader::MAX_ROWS + 1), 'This file has 50,001 rows. Import up to 50,000 at a time'],
]);
