<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

use Carbon\CarbonImmutable;

/**
 * A completed task or a past event about a contact, as a note on that
 * person's timeline.
 *
 * Its text begins with who wrote it in Salesforce, as DonorOS logs an
 * imported note under the person who started the import. Each keeps its
 * Salesforce ID, which no task and event share. A task still open, an
 * event still to come, a private event, and a mass email are left out, and
 * only counted.
 */
final class NoteRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'constituent_legacy_id', 'occurred_on', 'type', 'subject', 'body'];

    /**
     * @var list<string>
     */
    public const array TASK_COLUMNS = ['Id', 'WhoId', 'Subject', 'Description', 'IsClosed', 'TaskSubtype', 'ActivityDate', 'CompletedDateTime', 'CreatedDate', 'CreatedBy.Name'];

    /**
     * @var list<string>
     */
    public const array EVENT_COLUMNS = ['Id', 'WhoId', 'Subject', 'Description', 'IsPrivate', 'ActivityDate', 'StartDateTime', 'CreatedBy.Name'];

    /**
     * The type an organization gives an activity, which it may hide.
     *
     * @var list<string>
     */
    public const array OPTIONAL = ['Type'];

    public const string OPEN_TASKS = 'tasks not completed';

    public const string EVENTS_TO_COME = 'events not yet past';

    public const string PRIVATE_EVENTS = 'private events';

    public const string MASS_EMAILS = 'mass emails';

    public const string ABOUT_NO_CONTACT = 'tasks and events about no contact';

    public const string EMPTY = 'tasks and events with no text';

    /**
     * What the ID of every contact begins with. An activity may be about a
     * lead instead, whose ID does not.
     */
    private const string CONTACT = '003';

    /**
     * The kinds of contact, by what Salesforce or the organization calls them.
     */
    private const array KINDS = ['call' => 'call', 'email' => 'email', 'meeting' => 'meeting'];

    public function task(Record $task): Mapped
    {
        $subtype = $task->text('TaskSubtype');

        return match (true) {
            $task->flag('IsClosed') !== true => Mapped::leftOut(self::OPEN_TASKS),
            $subtype === 'ListEmail' => Mapped::leftOut(self::MASS_EMAILS),
            default => $this->note($task, $this->dateOfTask($task), self::KINDS[mb_strtolower($subtype)] ?? self::KINDS[mb_strtolower($task->text('Type'))] ?? 'note'),
        };
    }

    public function event(Record $event): Mapped
    {
        $date = $event->date('ActivityDate') !== '' ? $event->date('ActivityDate') : $event->date('StartDateTime');

        return match (true) {
            $event->flag('IsPrivate') === true => Mapped::leftOut(self::PRIVATE_EVENTS),
            $date >= $this->today() => Mapped::leftOut(self::EVENTS_TO_COME),
            default => $this->note($event, $date, self::KINDS[mb_strtolower($event->text('Type'))] ?? 'meeting'),
        };
    }

    private function note(Record $activity, string $date, string $kind): Mapped
    {
        $contact = $activity->id('WhoId');
        $subject = $activity->text('Subject');
        $text = $activity->text('Description');

        if (! str_starts_with($contact, self::CONTACT)) {
            return Mapped::leftOut(self::ABOUT_NO_CONTACT);
        }

        if ($subject === '' && $text === '') {
            return Mapped::leftOut(self::EMPTY);
        }

        $author = $activity->text('CreatedBy.Name');
        $about = $author === '' ? '' : "Written in Salesforce by {$author}.";

        return new Mapped([[
            'legacy_id' => $activity->id('Id'),
            'constituent_legacy_id' => $contact,
            'occurred_on' => $date,
            'type' => $kind,
            'subject' => mb_substr($subject, 0, 255),
            'body' => trim($about.($about !== '' && $text !== '' ? "\n\n" : '').$text),
        ]]);
    }

    /**
     * The day a task is dated, or, when that is still to come or it has
     * none, the day it was completed or written.
     */
    private function dateOfTask(Record $task): string
    {
        $dates = [$task->date('ActivityDate'), $task->date('CompletedDateTime'), $task->date('CreatedDate')];

        return array_find($dates, fn (string $date): bool => $date !== '' && $date <= $this->today()) ?? '';
    }

    private function today(): string
    {
        return CarbonImmutable::now()->toDateString();
    }
}
