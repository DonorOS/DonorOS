<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

use Carbon\CarbonImmutable;

/**
 * A completed Neon CRM activity as a note on a constituent's timeline.
 *
 * Its text begins with who entered it in Neon CRM, as DonorOS logs an
 * imported note under the person who started the import. An activity may
 * name several accounts, and is a note about each, so its legacy ID is its
 * own ID and the account's. One that is still to be done is a task and not
 * history: it is left out, and only counted.
 */
final class NoteRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'constituent_legacy_id', 'occurred_on', 'type', 'subject', 'body'];

    public const string NOT_DONE = 'activities that are not completed';

    public const string ABOUT_NO_ONE = 'activities that name no account';

    public const string EMPTY = 'activities with no subject and no text';

    private const int LONGEST_SUBJECT = 255;

    /**
     * Words in an activity's type, and the kind of contact each makes it. A
     * type with none is a note.
     */
    private const array KINDS = [
        'call' => 'call',
        'phone' => 'call',
        'voicemail' => 'call',
        'email' => 'email',
        'e-mail' => 'email',
        'meeting' => 'meeting',
        'visit' => 'meeting',
        'lunch' => 'meeting',
        'tour' => 'meeting',
        'in person' => 'meeting',
    ];

    public function map(Record $activity): Mapped
    {
        $occurredOn = $this->dateOf($activity);

        if (! $this->isDone($activity) || $occurredOn > CarbonImmutable::now()->toDateString()) {
            return new Mapped([], [self::NOT_DONE => 1]);
        }

        $accounts = $this->accounts($activity);
        $subject = $activity->text('subject');
        $text = $activity->text('note');

        if ($subject === '' && $text === '') {
            return new Mapped([], [self::EMPTY => 1]);
        }

        if ($accounts === []) {
            return new Mapped([], [self::ABOUT_NO_ONE => 1]);
        }

        $body = $this->body($activity, $subject, $text);
        $kind = $this->kind($activity->nameOf('activityType'));

        return new Mapped(array_map(fn (string $accountId): array => [
            'legacy_id' => $activity->id('id').'-'.$accountId,
            'constituent_legacy_id' => $accountId,
            'occurred_on' => $occurredOn,
            'type' => $kind,
            'subject' => mb_substr($subject, 0, self::LONGEST_SUBJECT),
            'body' => $body,
        ], $accounts));
    }

    /**
     * Whether it happened: Neon CRM's status, or the organization's own,
     * says that it is complete.
     */
    private function isDone(Record $activity): bool
    {
        return array_any(
            ['status', 'customStatus'],
            fn (string $key): bool => in_array(mb_strtolower($activity->nameOf($key)), ['complete', 'completed'], true),
        );
    }

    /**
     * The day it began, or the day it was entered when it has none.
     */
    private function dateOf(Record $activity): string
    {
        $dates = $activity->record('activityDates') ?? new Record([]);

        return match (true) {
            $dates->date('startDate') !== '' => $dates->date('startDate'),
            $dates->date('endDate') !== '' => $dates->date('endDate'),
            default => $activity->record('timestamps')?->date('createdDateTime') ?? '',
        };
    }

    /**
     * The accounts it names. Neon CRM may write several in one value.
     *
     * @return list<string>
     */
    private function accounts(Record $activity): array
    {
        $ids = [];

        foreach ($activity->records('clientAccount') as $client) {
            preg_match_all('/\d+/', $client->text('accountId'), $matches);
            array_push($ids, ...$matches[0]);
        }

        return array_values(array_unique($ids));
    }

    private function body(Record $activity, string $subject, string $text): string
    {
        $author = $activity->record('timestamps')?->text('createdBy') ?? '';
        $type = $activity->nameOf('activityType');

        $about = implode("\n", array_filter([
            // A number is the ID of a user, and names no one.
            $author === '' || ctype_digit($author) ? '' : "Written in Neon CRM by {$author}.",
            $type === '' ? '' : "Activity type: {$type}.",
            // A subject too long to keep as one is kept whole here.
            mb_strlen($subject) > self::LONGEST_SUBJECT ? $subject : '',
        ], fn (string $line): bool => $line !== ''));

        return trim($about.($about !== '' && $text !== '' ? "\n\n" : '').$text);
    }

    private function kind(string $type): string
    {
        // Whole words, so that a tournament is not a tour.
        return array_find(self::KINDS, fn (string $kind, string $word): bool => preg_match("/\\b{$word}s?\\b/i", $type) === 1) ?? 'note';
    }
}
