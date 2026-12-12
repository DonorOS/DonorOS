<?php

declare(strict_types=1);

use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\CustomFieldDefinition;
use App\Models\Fund;

it('offers only records that are not archived for new work', function (string $model) {
    $current = $model::factory()->create();
    $model::factory()->archived()->create();

    $offered = $model::query()->active()->pluck('id')->all();

    expect($offered)->toBe([$current->id]);
})->with([
    'constituents' => [Constituent::class],
    'funds' => [Fund::class],
    'campaigns' => [Campaign::class],
    'custom field definitions' => [CustomFieldDefinition::class],
]);

it('finds the archived records', function () {
    Fund::factory()->create();
    $archived = Fund::factory()->archived()->create();

    $found = Fund::query()->archived()->pluck('id')->all();

    expect($found)->toBe([$archived->id]);
});

it('keeps archived records in an unscoped query', function () {
    Fund::factory()->create();
    Fund::factory()->archived()->create();

    $count = Fund::query()->count();

    expect($count)->toBe(2);
});

it('reports whether a record is archived', function () {
    $current = Fund::factory()->create();
    $archived = Fund::factory()->archived()->create();

    expect($current->isArchived())->toBeFalse()
        ->and($archived->isArchived())->toBeTrue();
});
