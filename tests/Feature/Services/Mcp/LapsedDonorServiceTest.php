<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Models\Constituent;
use App\Models\Fund;
use App\Services\Mcp\Data\Page;
use App\Services\Mcp\LapsedDonorService;
use Illuminate\Support\Facades\DB;

/*
 * The lapsed donors an AI connection is given are filtered, counted,
 * summed, sorted, and paged in the database. Only a page is ever loaded.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('pages the lapsed donors, with a count and a sum of all of them', function () {
    $donors = Constituent::factory()->count(Page::PER_PAGE + 3)->create();
    $donors->each(fn (Constituent $donor, int $index) => recordGift($donor, 1_000 * ($index + 1), giftDate: '2025-06-01'));

    $service = app(LapsedDonorService::class);
    $first = $service->find('lybunt', null, null, 1);
    $second = $service->find('lybunt', null, null, 2);

    $everyone = $donors->count();
    $sum = (int) (1_000 * $everyone * ($everyone + 1) / 2);

    expect($first['page']->items)->toHaveCount(Page::PER_PAGE)
        ->and($first['page']->total)->toBe($everyone)
        ->and($first['page']->hasMore())->toBeTrue()
        ->and($first['total_cents'])->toBe($sum)
        // Largest first: the last donor created gave the most.
        ->and($first['page']->items->first()['donor']->id)->toBe($donors->last()->id)
        ->and($first['page']->items->first()['lapsed']->previousCents)->toBe(1_000 * $everyone)
        ->and($second['page']->items)->toHaveCount(3)
        ->and($second['page']->total)->toBe($everyone)
        ->and($second['page']->hasMore())->toBeFalse()
        ->and($second['total_cents'])->toBe($sum)
        ->and($second['page']->items->last()['donor']->id)->toBe($donors->first()->id)
        ->and($second['page']->items->pluck('lapsed.previousCents')->all())->toBe([3_000, 2_000, 1_000]);
});

it('counts and sums only the donors a filter keeps', function () {
    $building = Fund::factory()->create();
    $toBuilding = Constituent::factory()->create();
    $large = Constituent::factory()->create();
    $small = Constituent::factory()->create();
    $archived = Constituent::factory()->archived()->create();
    $abroad = Constituent::factory()->create();
    recordGift($toBuilding, 40_000, giftDate: '2025-06-01', designations: [new DesignationData($building)]);
    recordGift($large, 150_000, giftDate: '2025-06-01');
    recordGift($small, 2_000, giftDate: '2025-06-01');
    recordGift($archived, 900_000, giftDate: '2025-06-01', designations: [new DesignationData($building)]);
    recordGift($abroad, 700_000, giftDate: '2025-06-01', currency: 'CAD');

    $service = app(LapsedDonorService::class);
    $all = $service->find('lybunt', null, null, 1);
    $atLeast = $service->find('lybunt', 40_000, null, 1);
    $ofFund = $service->find('lybunt', null, $building->id, 1);

    expect($all['page']->items->pluck('donor.id')->all())->toBe([$large->id, $toBuilding->id, $small->id])
        ->and($all['page']->total)->toBe(3)
        ->and($all['total_cents'])->toBe(192_000)
        ->and($atLeast['page']->items->pluck('donor.id')->all())->toBe([$large->id, $toBuilding->id])
        ->and($atLeast['total_cents'])->toBe(190_000)
        ->and($ofFund['page']->items->pluck('donor.id')->all())->toBe([$toBuilding->id])
        ->and($ofFund['page']->total)->toBe(1)
        ->and($ofFund['total_cents'])->toBe(40_000);
});

it('finds donors who gave some year before last and not since', function () {
    $longLapsed = Constituent::factory()->create();
    $lastYearOnly = Constituent::factory()->create();
    recordGift($longLapsed, 60_000, giftDate: '2023-06-01');
    recordGift($lastYearOnly, 10_000, giftDate: '2025-06-01');

    $sybunt = app(LapsedDonorService::class)->find('sybunt', null, null, 1);

    expect($sybunt['page']->items->pluck('donor.id')->all())->toBe([$longLapsed->id])
        ->and($sybunt['total_cents'])->toBe(60_000);
});

it('binds no more parameters for more lapsed donors', function () {
    $lapse = fn (int $donors) => Constituent::factory()->count($donors)->create()
        ->each(fn (Constituent $donor) => recordGift($donor, 5_000, giftDate: '2025-06-01'));

    // The parameters bound by the statements that find, count, and sum the lapsed donors.
    $bound = function (): int {
        DB::enableQueryLog();
        app(LapsedDonorService::class)->find('lybunt', null, null, 1);
        $statements = collect(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $statements
            ->filter(fn (array $statement): bool => str_contains($statement['query'], 'previous'))
            ->sum(fn (array $statement): int => count($statement['bindings']));
    };

    $lapse(2);
    $forTwo = $bound();
    $lapse(18);

    expect(app(LapsedDonorService::class)->find('lybunt', null, null, 1)['page']->total)->toBe(20)
        ->and($bound())->toBe($forTwo);
});
