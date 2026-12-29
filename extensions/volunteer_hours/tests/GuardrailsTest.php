<?php

declare(strict_types=1);

use App\Models\Constituent;
use App\Models\User;
use DonorOS\VolunteerHours\Actions\LogShiftAction;
use DonorOS\VolunteerHours\Actions\MoveShiftsAction;
use DonorOS\VolunteerHours\Actions\RemoveShiftAction;

/*
 * The rules every extension is held to. Keep this file in an extension of
 * your own, and add to the first test whatever yours learns to do.
 */

it('writes to no table but its own', function (): void {
    // What the core does first is the core's own work.
    $user = User::factory()->create();
    [$elena, $sam] = Constituent::factory()->count(2)->create();

    // Every statement run inside is recorded, and a write to a table
    // without the prefix fails the test.
    $written = expectWritesOnlyTo('ext_volunteer_hours_', function () use ($user, $elena, $sam): void {
        $shift = app(LogShiftAction::class)->handle($elena, '2026-12-01', 60, 'Packing boxes', $user);
        app(MoveShiftsAction::class)->handle($sam->id, $elena->id);
        app(RemoveShiftAction::class)->handle($shift);
    });

    expect($written)->toBe(array_fill(0, 3, 'ext_volunteer_hours_shifts'));
});

it('passes the check DonorOS runs on every extension', function (): void {
    $this->artisan('donoros:extension:check volunteer_hours')->assertSuccessful();
});
