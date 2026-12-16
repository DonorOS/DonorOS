<?php

declare(strict_types=1);

use App\Actions\Constituents\DismissDuplicateAction;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\DuplicateDismissal;
use App\Models\User;

it('records that two constituents are different, the lower id first', function () {
    $user = User::factory()->create();
    [$first, $second] = [Constituent::factory()->create(), Constituent::factory()->create()];

    $dismissal = app(DismissDuplicateAction::class)->handle($second, $first, $user);

    expect($dismissal->only(['constituent_id', 'other_constituent_id', 'dismissed_by']))
        ->toBe(['constituent_id' => $first->id, 'other_constituent_id' => $second->id, 'dismissed_by' => $user->id])
        ->and($first->refresh()->isArchived())->toBeFalse()
        ->and($second->refresh()->isArchived())->toBeFalse();
});

it('records a pair once, whichever way round it is given', function () {
    [$first, $second] = [Constituent::factory()->create(), Constituent::factory()->create()];
    $dismiss = app(DismissDuplicateAction::class);

    $once = $dismiss->handle($first, $second);
    $again = $dismiss->handle($second, $first, User::factory()->create());

    expect($again->is($once))->toBeTrue()
        ->and($again->dismissed_by)->toBeNull()
        ->and(DuplicateDismissal::query()->count())->toBe(1);
});

it('refuses to compare a record with itself', function () {
    $constituent = Constituent::factory()->create();

    expect(fn () => app(DismissDuplicateAction::class)->handle($constituent, $constituent))
        ->toThrow(InvariantViolationException::class, 'A record cannot be compared with itself.');
});

it('refuses a record that no longer exists', function () {
    [$first, $second] = [Constituent::factory()->create(), Constituent::factory()->create()];
    Constituent::query()->whereKey($second->id)->delete();

    expect(fn () => app(DismissDuplicateAction::class)->handle($first, $second))
        ->toThrow(InvariantViolationException::class, 'One of the two records no longer exists.');
});

it('offers a pair for review again', function () {
    $dismiss = app(DismissDuplicateAction::class);
    $dismissal = $dismiss->handle(Constituent::factory()->create(), Constituent::factory()->create());

    $dismiss->undo($dismissal);

    expect(DuplicateDismissal::query()->count())->toBe(0);
});

it('forgets a pair when either record is removed', function () {
    [$first, $second] = [Constituent::factory()->create(), Constituent::factory()->create()];
    app(DismissDuplicateAction::class)->handle($first, $second);

    $second->delete();

    expect(DuplicateDismissal::query()->count())->toBe(0);
});
