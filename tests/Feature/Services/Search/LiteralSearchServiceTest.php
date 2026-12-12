<?php

declare(strict_types=1);

use App\Models\Fund;
use App\Services\Search\LiteralSearchService;

it('makes the wildcards and the escape character literal', function (string $typed, string $escaped) {
    expect(app(LiteralSearchService::class)->escape($typed))->toBe($escaped);
})->with([
    'a percent sign' => ['100%', '100!%'],
    'an underscore' => ['ada_lovelace', 'ada!_lovelace'],
    'the escape character' => ['Thank you!', 'Thank you!!'],
    'all three' => ['!_%', '!!!_!%'],
    'plain text' => ['General Fund', 'General Fund'],
]);

it('builds a pattern for text anywhere in a value, without the spaces around it', function () {
    expect(app(LiteralSearchService::class)->containing('  50% off '))->toBe('%50!% off%');
});

it('keeps only the rows that contain the text as it was typed', function (string $typed, array $found) {
    foreach (['100% Match', '1000 Friends', 'Annual_Fund', 'Annual Fund', 'Thank You! Fund'] as $name) {
        Fund::factory()->create(['name' => $name]);
    }

    $names = app(LiteralSearchService::class)
        ->whereContains(Fund::query(), 'name', $typed)
        ->orderBy('id')
        ->pluck('name')
        ->all();

    expect($names)->toBe($found);
})->with([
    'a percent sign is not "anything"' => ['100%', ['100% Match']],
    'a lone percent sign' => ['%', ['100% Match']],
    'an underscore is not "any one character"' => ['Annual_Fund', ['Annual_Fund']],
    'a lone underscore' => ['_', ['Annual_Fund']],
    'the escape character' => ['you!', ['Thank You! Fund']],
    'any case' => ['annual_fund', ['Annual_Fund']],
    'plain text still matches part of a value' => ['annual', ['Annual_Fund', 'Annual Fund']],
]);

it('joins a group of conditions with or', function () {
    Fund::factory()->create(['name' => '100% Match', 'code' => 'MATCH']);
    Fund::factory()->create(['name' => 'Building Fund', 'code' => 'BLDG_26']);
    Fund::factory()->create(['name' => 'General Fund', 'code' => 'BLDGX26']);

    $search = app(LiteralSearchService::class);
    $query = Fund::query();
    $search->whereContains($query, 'name', '100%');
    $search->whereContains($query, 'code', 'BLDG_', 'or');

    expect($query->orderBy('id')->pluck('name')->all())->toBe(['100% Match', 'Building Fund']);
});
