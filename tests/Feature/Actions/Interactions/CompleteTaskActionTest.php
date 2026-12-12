<?php

declare(strict_types=1);

use App\Actions\Interactions\CompleteTaskAction;
use App\Exceptions\InvariantViolationException;
use App\Models\Interaction;

it('marks a task as done now', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $task = Interaction::factory()->task()->create();

    $completed = app(CompleteTaskAction::class)->handle($task);

    expect($completed->completed_at?->toDateTimeString())->toBe('2026-12-12 10:00:00')
        ->and($task->refresh()->completed_at)->not->toBeNull();
});

it('refuses to complete a task twice', function () {
    $this->travelTo('2026-12-01 09:00:00');
    $task = Interaction::factory()->task()->create(['completed_at' => now()]);

    $this->travelTo('2026-12-12 10:00:00');

    expect(fn () => app(CompleteTaskAction::class)->handle($task))
        ->toThrow(InvariantViolationException::class, 'This task is already complete.');

    expect($task->refresh()->completed_at?->toDateString())->toBe('2026-12-01');
});

it('refuses to complete something that is not a task', function () {
    $note = Interaction::factory()->create();

    expect(fn () => app(CompleteTaskAction::class)->handle($note))
        ->toThrow(InvariantViolationException::class, 'Only a task can be completed.');

    expect($note->refresh()->completed_at)->toBeNull();
});
