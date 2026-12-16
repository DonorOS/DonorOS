<?php

declare(strict_types=1);

use App\Actions\Funds\Data\FundData;
use App\Actions\Funds\ManageFundsAction;
use App\Enums\FundRestriction;
use App\Exceptions\InvariantViolationException;
use App\Models\Fund;

/*
 * Funds are written through one action, by the workspace, by setup, and by
 * an import alike.
 */

it('creates a fund, tidying what was typed', function () {
    $fund = app(ManageFundsAction::class)->create(new FundData(
        name: '  Scholarship   Fund ',
        code: ' SCHOLAR ',
        glCode: ' 4300-10 ',
        restriction: FundRestriction::Restricted,
        description: "  Tuition help.\n",
        isPublic: true,
    ));

    expect($fund->refresh()->only(['name', 'code', 'gl_code', 'restriction', 'description', 'is_public', 'archived_at']))->toBe([
        'name' => 'Scholarship Fund',
        'code' => 'SCHOLAR',
        'gl_code' => '4300-10',
        'restriction' => FundRestriction::Restricted,
        'description' => 'Tuition help.',
        'is_public' => true,
        'archived_at' => null,
    ]);
});

it('keeps a blank code, GL code, and description as nothing', function () {
    $fund = app(ManageFundsAction::class)->create(new FundData(name: 'General Fund', code: ' ', glCode: '', description: "\n"));

    expect($fund->refresh())
        ->code->toBeNull()
        ->gl_code->toBeNull()
        ->description->toBeNull()
        ->restriction->toBe(FundRestriction::Unrestricted)
        ->is_public->toBeFalse();
});

it('refuses a fund a rule does not allow', function (FundData $data, string $reason) {
    Fund::factory()->create(['name' => 'General Fund', 'code' => 'GEN']);

    expect(fn () => app(ManageFundsAction::class)->create($data))->toThrow(InvariantViolationException::class, $reason)
        ->and(Fund::query()->count())->toBe(1);
})->with([
    'no name' => [fn () => new FundData(name: '   '), 'Give the fund a name.'],
    'a name that is too long' => [fn () => new FundData(name: str_repeat('a', 256)), 'at most 255 characters'],
    'a code that is too long' => [fn () => new FundData(name: 'Building Fund', code: str_repeat('B', 33)), 'at most 32 characters'],
    'a GL code that is too long' => [fn () => new FundData(name: 'Building Fund', glCode: str_repeat('4', 65)), 'at most 64 characters'],
    'a name in use' => [fn () => new FundData(name: 'General Fund'), 'Another fund is already named General Fund.'],
    'a name in use in another case' => [fn () => new FundData(name: 'general  FUND'), 'Another fund is already named general FUND.'],
    'a code in use in another case' => [fn () => new FundData(name: 'Building Fund', code: 'gen'), 'Another fund already has the code gen.'],
]);

it('changes a fund and lets it keep its own name and code', function () {
    $fund = Fund::factory()->create(['name' => 'General Fund', 'code' => 'GEN', 'gl_code' => '4000-10']);

    app(ManageFundsAction::class)->update($fund, new FundData(name: 'General fund', code: 'gen', glCode: '4000-99', isPublic: true));

    expect($fund->refresh()->only(['name', 'code', 'gl_code', 'is_public']))->toBe([
        'name' => 'General fund',
        'code' => 'gen',
        'gl_code' => '4000-99',
        'is_public' => true,
    ]);
});

it('refuses to give a fund the name or code of another', function (FundData $data, string $reason) {
    Fund::factory()->create(['name' => 'General Fund', 'code' => 'GEN']);
    $fund = Fund::factory()->create(['name' => 'Building Fund', 'code' => 'BLD']);

    expect(fn () => app(ManageFundsAction::class)->update($fund, $data))->toThrow(InvariantViolationException::class, $reason)
        ->and($fund->refresh()->only(['name', 'code']))->toBe(['name' => 'Building Fund', 'code' => 'BLD']);
})->with([
    'the name' => [fn () => new FundData(name: 'General Fund', code: 'BLD'), 'Another fund is already named General Fund.'],
    'the code' => [fn () => new FundData(name: 'Building Fund', code: 'GEN'), 'Another fund already has the code GEN.'],
]);

it('reads a fund as it stands, to change one thing about it', function () {
    $fund = Fund::factory()->create(['name' => 'General Fund', 'code' => 'GEN', 'gl_code' => '4000-10', 'restriction' => FundRestriction::Restricted, 'description' => 'Where it is needed most.']);

    app(ManageFundsAction::class)->update($fund, FundData::from($fund, isPublic: true));

    expect($fund->refresh()->only(['name', 'code', 'gl_code', 'restriction', 'description', 'is_public']))->toBe([
        'name' => 'General Fund',
        'code' => 'GEN',
        'gl_code' => '4000-10',
        'restriction' => FundRestriction::Restricted,
        'description' => 'Where it is needed most.',
        'is_public' => true,
    ]);
});
