<?php

declare(strict_types=1);

use App\Contracts\Extensions\PublicDemo;
use App\Models\Constituent;
use DonorOS\VolunteerHours\Actions\SeedDemoShiftsAction;
use DonorOS\VolunteerHours\Models\Shift;
use DonorOS\VolunteerHours\VolunteerHoursExtension;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * A public demo starts with a few shifts to look at.
 */

it('gives a demo a few shifts, once', function (): void {
    Constituent::factory()->count(4)->create();

    (new VolunteerHoursExtension)->seedDemoData();

    expect(Shift::query()->count())->toBe(12)
        ->and(app(SeedDemoShiftsAction::class)->handle())->toBe(0);
});

it('gives nothing to an installation that is not a demo', function (): void {
    Constituent::factory()->count(4)->create();
    $this->mock(PublicDemo::class)->shouldReceive('isEnabled')->andReturn(false);

    expect(app(SeedDemoShiftsAction::class)->handle())->toBe(0);
});
