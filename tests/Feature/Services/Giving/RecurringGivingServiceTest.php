<?php

declare(strict_types=1);

use App\Enums\RecurringFrequency;
use App\Models\Constituent;
use App\Models\RecurringPlan;
use App\Services\Giving\RecurringGivingService;

it('counts the donors with an active monthly plan and what the plans total each month', function () {
    $twoPlans = Constituent::factory()->create();

    RecurringPlan::factory()->create(['constituent_id' => $twoPlans->id, 'amount_cents' => 2_500]);
    RecurringPlan::factory()->create(['constituent_id' => $twoPlans->id, 'amount_cents' => 1_000]);
    RecurringPlan::factory()->create(['amount_cents' => 5_000]);

    RecurringPlan::factory()->create(['amount_cents' => 9_999, 'frequency' => RecurringFrequency::Annual]);
    RecurringPlan::factory()->create(['amount_cents' => 9_999, 'currency' => 'CAD']);
    RecurringPlan::factory()->pastDue()->create(['amount_cents' => 9_999]);
    RecurringPlan::factory()->failed()->create(['amount_cents' => 9_999]);
    RecurringPlan::factory()->canceled()->create(['amount_cents' => 9_999]);

    $sustainers = app(RecurringGivingService::class)->monthlySustainers('USD');

    expect($sustainers->count)->toBe(2)
        ->and($sustainers->monthlyCents)->toBe(8_500)
        ->and($sustainers->currency)->toBe('USD');
});

it('reports none when there are no plans', function () {
    $sustainers = app(RecurringGivingService::class)->monthlySustainers('USD');

    expect([$sustainers->count, $sustainers->monthlyCents])->toBe([0, 0]);
});
