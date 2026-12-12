<?php

declare(strict_types=1);

use App\Actions\Interactions\Data\InteractionData;
use App\Actions\Interactions\LogInteractionAction;
use App\Enums\InteractionType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('logs a note about a constituent, dated now', function () {
    $person = Constituent::factory()->create();
    $staff = User::factory()->create();

    $note = app(LogInteractionAction::class)->handle(new InteractionData(
        type: InteractionType::Call,
        constituent: $person,
        subject: '  Thank-you call ',
        body: 'Left a voicemail.',
        author: $staff,
    ));

    expect($note->refresh()->only(['type', 'constituent_id', 'household_id', 'gift_id', 'subject', 'body', 'created_by', 'assigned_to', 'due_on']))->toBe([
        'type' => InteractionType::Call,
        'constituent_id' => $person->id,
        'household_id' => null,
        'gift_id' => null,
        'subject' => 'Thank-you call',
        'body' => 'Left a voicemail.',
        'created_by' => $staff->id,
        'assigned_to' => null,
        'due_on' => null,
    ])->and($note->occurred_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');
});

it('logs a note about a household or a gift', function () {
    [$primary] = couple();
    $gift = recordGift($primary, 5_000);
    $log = app(LogInteractionAction::class);

    $aboutHousehold = $log->handle(new InteractionData(InteractionType::Note, household: $primary->household, body: 'Moved in June.'));
    $aboutGift = $log->handle(new InteractionData(InteractionType::Note, gift: $gift, body: 'Came with a kind letter.'));

    expect([$aboutHousehold->constituent_id, $aboutHousehold->household_id, $aboutHousehold->gift_id])->toBe([null, $primary->household_id, null])
        ->and([$aboutGift->constituent_id, $aboutGift->household_id, $aboutGift->gift_id])->toBe([null, null, $gift->id]);
});

it('opens a task with a due date, assigned to its author unless someone else is named', function () {
    $person = Constituent::factory()->create();
    [$author, $colleague] = User::factory()->count(2)->create()->all();
    $log = app(LogInteractionAction::class);

    $own = $log->handle(new InteractionData(InteractionType::Task, constituent: $person, subject: 'Send a renewal letter', dueOn: '2026-12-19', author: $author));
    $delegated = $log->handle(new InteractionData(InteractionType::Task, constituent: $person, subject: 'Call back', assignee: $colleague, author: $author));

    expect($own->refresh()->due_on?->toDateString())->toBe('2026-12-19')
        ->and($own->occurred_at)->toBeNull()
        ->and($own->completed_at)->toBeNull()
        ->and($own->assigned_to)->toBe($author->id)
        ->and($delegated->assigned_to)->toBe($colleague->id);
});

it('refuses an interaction that breaks a rule', function (Closure $data, string $message) {
    expect(fn () => app(LogInteractionAction::class)->handle($data()))
        ->toThrow(InvariantViolationException::class, $message);

    $this->assertDatabaseCount('interactions', 0);
})->with([
    'about no one' => [
        fn () => new InteractionData(InteractionType::Note, body: 'Orphan note'),
        'An interaction is about one constituent, one household, or one gift.',
    ],
    'about a person and their household at once' => [
        function () {
            $person = Constituent::factory()->create();

            return new InteractionData(InteractionType::Note, constituent: $person, household: $person->household, body: 'Two subjects');
        },
        'An interaction is about one constituent, one household, or one gift.',
    ],
    'with nothing written' => [
        fn () => new InteractionData(InteractionType::Note, constituent: Constituent::factory()->create(), subject: ' ', body: ''),
        'Write a subject or a note.',
    ],
    'a due date on something that is not a task' => [
        fn () => new InteractionData(InteractionType::Call, constituent: Constituent::factory()->create(), body: 'Called', dueOn: '2026-12-19'),
        'Only a task has a due date.',
    ],
]);
