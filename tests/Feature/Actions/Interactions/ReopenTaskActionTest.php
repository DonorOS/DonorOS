<?php

declare(strict_types=1);

use App\Actions\Interactions\ReopenTaskAction;
use App\Exceptions\InvariantViolationException;
use App\Models\Interaction;

it('puts a completed task back on the list', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $task = Interaction::factory()->task()->create(['due_on' => '2026-12-19', 'completed_at' => now()]);

    $reopened = app(ReopenTaskAction::class)->handle($task);

    expect($reopened->completed_at)->toBeNull()
        ->and($task->refresh()->completed_at)->toBeNull()
        ->and($task->due_on?->toDateString())->toBe('2026-12-19');
});

it('refuses to reopen a task that is still open', function () {
    $task = Interaction::factory()->task()->create();

    expect(fn () => app(ReopenTaskAction::class)->handle($task))
        ->toThrow(InvariantViolationException::class, 'This task is already open.');
});

it('refuses to reopen something that is not a task', function () {
    $note = Interaction::factory()->create();

    expect(fn () => app(ReopenTaskAction::class)->handle($note))
        ->toThrow(InvariantViolationException::class, 'Only a task can be reopened.');
});
