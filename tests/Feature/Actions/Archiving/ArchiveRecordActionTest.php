<?php

declare(strict_types=1);

use App\Actions\Archiving\ArchiveRecordAction;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;

it('archives a record and takes it out of the choices for new work', function (Closure $record) {
    $this->travelTo('2026-12-12 10:00:00');
    $record = $record();

    app(ArchiveRecordAction::class)->archive($record);

    expect($record->refresh()->isArchived())->toBeTrue()
        ->and($record->archived_at?->toDateTimeString())->toBe('2026-12-12 10:00:00')
        ->and($record->newQuery()->active()->count())->toBe(0);
})->with([
    'a constituent' => [fn () => Constituent::factory()->create()],
    'a fund' => [fn () => Fund::factory()->create()],
    'a campaign' => [fn () => Campaign::factory()->create()],
]);

it('puts an archived record back into use', function () {
    $fund = Fund::factory()->archived()->create();

    app(ArchiveRecordAction::class)->restore($fund);

    expect($fund->refresh()->isArchived())->toBeFalse()
        ->and(Fund::query()->active()->count())->toBe(1);
});

it('keeps the date a record was first archived', function () {
    $this->travelTo('2026-01-05 09:00:00');
    $fund = Fund::factory()->create();
    app(ArchiveRecordAction::class)->archive($fund);

    $this->travelTo('2026-12-12 10:00:00');
    app(ArchiveRecordAction::class)->archive($fund);

    expect($fund->refresh()->archived_at?->toDateString())->toBe('2026-01-05');
});

it('keeps an archived donor\'s gifts in revenue', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 25_000);

    app(ArchiveRecordAction::class)->archive($donor);

    expect(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(25_000);
});
