<?php

declare(strict_types=1);

use App\Models\Constituent;
use App\Models\Interaction;
use App\Models\RecurringPlan;
use App\Services\Stewardship\Data\StewardshipItem;
use App\Services\Stewardship\StewardshipQueueService;

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('lists failed and past-due recurring plans and open tasks', function () {
    $failed = RecurringPlan::factory()->failed()->create();
    $pastDue = RecurringPlan::factory()->pastDue()->create();
    $task = Interaction::factory()->task()->create();

    RecurringPlan::factory()->create();
    RecurringPlan::factory()->canceled()->create();
    Interaction::factory()->task()->create(['completed_at' => now()]);
    Interaction::factory()->create();

    $queue = app(StewardshipQueueService::class);

    expect($queue->items()->map(fn (StewardshipItem $item): string => $item->key)->sort()->values()->all())
        ->toBe(collect(["plan-{$failed->id}", "plan-{$pastDue->id}", "task-{$task->id}"])->sort()->values()->all())
        ->and($queue->count())->toBe(3);
});

it('puts overdue tasks first, then failed plans, past-due plans, and tasks by due date', function () {
    $later = Interaction::factory()->task()->create(['due_on' => '2026-12-20']);
    $pastDue = RecurringPlan::factory()->pastDue()->create();
    $sooner = Interaction::factory()->task()->create(['due_on' => '2026-12-14']);
    $failed = RecurringPlan::factory()->failed()->create();
    $overdue = Interaction::factory()->task()->create(['due_on' => '2026-12-08']);

    expect(app(StewardshipQueueService::class)->items()->map(fn (StewardshipItem $item): string => $item->key)->all())->toBe([
        "task-{$overdue->id}",
        "plan-{$failed->id}",
        "plan-{$pastDue->id}",
        "task-{$sooner->id}",
        "task-{$later->id}",
    ]);
});

it('marks a task overdue only after its due date', function (string $dueOn, bool $isOverdue) {
    Interaction::factory()->task()->create(['due_on' => $dueOn]);

    expect(app(StewardshipQueueService::class)->items()->sole()->isOverdue)->toBe($isOverdue);
})->with([
    'due yesterday' => ['2026-12-11', true],
    'due today' => ['2026-12-12', false],
    'due tomorrow' => ['2026-12-13', false],
]);

it('says who to contact and why a plan needs attention', function () {
    $donor = Constituent::factory()->create();
    RecurringPlan::factory()->failed()->create([
        'constituent_id' => $donor->id,
        'failure_count' => 4,
        'last_failure_reason' => 'expired_card',
    ]);

    $item = app(StewardshipQueueService::class)->items()->sole();

    expect($item->constituent?->is($donor))->toBeTrue()
        ->and($item->heading)->toBe('Monthly gift payment failed')
        ->and($item->detail)->toBe('Expired card · 4 failed attempts');
});

it('points a household task at a member and a gift task at the donor', function () {
    [$primary] = couple();
    $donor = Constituent::factory()->create();

    Interaction::factory()->task()->aboutHousehold($primary->household)->create(['subject' => 'Update the address']);
    Interaction::factory()->task()->aboutGift(recordGift($donor, 5_000))->create(['subject' => 'Send the receipt']);

    $contacts = app(StewardshipQueueService::class)->items()
        ->mapWithKeys(fn (StewardshipItem $item): array => [$item->heading => $item->constituent?->id]);

    expect($contacts->all())->toBe(['Update the address' => $primary->id, 'Send the receipt' => $donor->id]);
});
