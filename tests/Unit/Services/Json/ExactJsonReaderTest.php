<?php

declare(strict_types=1);

use App\Services\Json\ExactJsonReader;

it('gives every number as the exact text it was written as', function (string $json, string $expected) {
    expect((new ExactJsonReader)->read("{\"amount\": {$json}}"))->toBe(['amount' => $expected]);
})->with([
    'a whole number' => ['1250', '1250'],
    'zero' => ['0', '0'],
    'an amount in cents' => ['1250.10', '1250.10'],
    'trailing zeros, as written' => ['1000.0', '1000.0'],
    'a negative amount' => ['-1000.00', '-1000.00'],
    'more digits than a float keeps' => ['12345678901234567.89', '12345678901234567.89'],
    'a whole number past the largest integer' => ['92233720368547758070', '92233720368547758070'],
    'a decimal a float cannot hold' => ['0.1', '0.1'],
]);

it('applies an exponent by moving the decimal point', function (string $json, string $expected) {
    expect((new ExactJsonReader)->read("[{$json}]"))->toBe([$expected]);
})->with([
    'a capital E' => ['1.5E3', '1500'],
    'a small e' => ['1e2', '100'],
    'a plus sign' => ['2.5e+1', '25'],
    'a negative exponent' => ['-2.5e-1', '-0.25'],
    'a point further left than the digits' => ['1.23e-5', '0.0000123'],
    'a point inside the digits' => ['12.345E1', '123.45'],
    'zeros the exponent adds' => ['7E4', '70000'],
    'zeros it keeps' => ['1.500E1', '15.00'],
    'a negative number' => ['-1.25E2', '-125'],
    'an exponent of zero' => ['3.5e0', '3.5'],
    'zero with an exponent' => ['0e5', '0'],
    'leading zeros an exponent leaves' => ['0.05E2', '5'],
]);

it('reads every other value as JSON is read', function () {
    $json = <<<'JSON'
        {"id": 100234, "name": "Ada \"the Countess\" Lovelace", "note": "Gave 1.5E3 in 2024, said \\\"thanks\\\"",
         "isPrimary": true, "isDeceased": false, "mergedIntoContactId": null, "city": "Zürich",
         "giftDesignations": [{"projectId": 311, "amountDesignated": 300.00}, {"projectId": 412, "amountDesignated": -2e2}],
         "empty": [], "nothing": {}}
        JSON;

    expect((new ExactJsonReader)->read($json))->toBe([
        'id' => '100234',
        'name' => 'Ada "the Countess" Lovelace',
        'note' => 'Gave 1.5E3 in 2024, said \"thanks\"',
        'isPrimary' => true,
        'isDeceased' => false,
        'mergedIntoContactId' => null,
        'city' => 'Zürich',
        'giftDesignations' => [['projectId' => '311', 'amountDesignated' => '300.00'], ['projectId' => '412', 'amountDesignated' => '-200']],
        'empty' => [],
        'nothing' => [],
    ]);
});

it('gives no float anywhere in what it reads', function () {
    $read = (new ExactJsonReader)->read('{"list": [{"amount": 0.1}, {"amount": 1e-7}, {"rate": [1.1, 2.2, 3.3e3]}], "total": 3}');
    $floats = [];

    array_walk_recursive($read, function (mixed $value) use (&$floats): void {
        if (is_float($value)) {
            $floats[] = $value;
        }
    });

    expect($floats)->toBe([])
        ->and($read['list'][1]['amount'])->toBe('0.0000001');
});

it('refuses what is not JSON, and a number too long to write out', function (string $json) {
    (new ExactJsonReader)->read($json);
})->throws(JsonException::class)->with([
    'not JSON' => ['<html>Service Unavailable</html>'],
    'an unclosed string' => ['{"name": "Ada'],
    'a number JSON does not allow' => ['{"amount": 01.5}'],
    'an exponent past a thousand places' => ['[1e1001]'],
    'an exponent too long for an integer' => ['[1e99999999999999999999]'],
    'a negative exponent too long for an integer' => ['[1e-99999999999999999999]'],
    'nothing' => [''],
]);
