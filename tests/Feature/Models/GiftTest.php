<?php

declare(strict_types=1);

use App\Enums\GiftStatus;
use App\Models\Gift;

it('separates posted gifts from drafts', function () {
    $draft = Gift::factory()->create();
    $posted = Gift::factory()->posted()->create();

    expect(Gift::query()->posted()->pluck('id')->all())->toBe([$posted->id])
        ->and(Gift::query()->draft()->pluck('id')->all())->toBe([$draft->id]);
});

it('starts as a draft', function () {
    $gift = Gift::factory()->create()->refresh();

    expect($gift->status)->toBe(GiftStatus::Draft)
        ->and($gift->isPosted())->toBeFalse()
        ->and($gift->posted_at)->toBeNull();
});

it('does not accept its posted state through mass assignment', function () {
    $gift = Gift::factory()->create();

    $gift->fill(['status' => GiftStatus::Posted, 'posted_at' => now(), 'posted_by' => 1]);

    expect($gift->status)->toBe(GiftStatus::Draft)
        ->and($gift->posted_at)->toBeNull()
        ->and($gift->posted_by)->toBeNull();
});

it('stores the gift date as a date with no time', function () {
    $gift = Gift::factory()->create(['gift_date' => '2026-03-15 21:45:00']);

    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'gift_date' => '2026-03-15']);
    expect($gift->refresh()->gift_date->format('Y-m-d H:i:s'))->toBe('2026-03-15 00:00:00');
});

it('finds gifts by date on the last day of a period', function () {
    $gift = Gift::factory()->create(['gift_date' => '2026-12-31']);

    $found = Gift::query()->where('gift_date', '<=', '2026-12-31')->pluck('id')->all();

    expect($found)->toBe([$gift->id]);
});
