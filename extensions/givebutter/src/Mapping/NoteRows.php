<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Mapping;

/**
 * What Givebutter holds of the contact made with someone, as notes on a
 * constituent's timeline.
 *
 * An activity a person logged keeps the ID `A-` and its Givebutter ID. The
 * one note Givebutter keeps on a contact's record keeps `N-` and the
 * contact's ID. An activity's text begins with who logged it in Givebutter,
 * when that is known, as DonorOS logs an imported note under the person who
 * started the import.
 *
 * Givebutter's activity feed is also its log of everything that happened to
 * a contact. What it sent to many people, and what other records already
 * hold, is left out and only counted.
 */
final class NoteRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'constituent_legacy_id', 'occurred_on', 'type', 'subject', 'body'];

    public const string MAILINGS = 'mass emails, texts, and mailings';

    public const string SOFT_CREDITS = 'soft credits, which Givebutter does not tie to a gift';

    public const string LOG_ENTRIES = 'entries of Givebutter\'s own log, such as a gift received or a tag added';

    public const string EMPTY = 'notes with no text';

    /**
     * The activities a person logs, the kind of contact each is, and what a
     * kind DonorOS has no word for is called.
     */
    private const array KINDS = [
        'note' => ['note', ''],
        'phone_call' => ['call', ''],
        'email' => ['email', ''],
        'meeting' => ['meeting', ''],
        'sms' => ['note', 'Text message'],
        'letter' => ['note', 'Letter'],
        'volunteer_activity' => ['note', 'Volunteer activity'],
        'completed_task' => ['note', 'Completed task'],
    ];

    public function activity(Record $activity, string $contactId): Mapped
    {
        $type = $activity->text('type');
        $about = $activity->text('resource_type');

        if ($type === 'soft_credited' || $about === 'soft_credit') {
            return Mapped::leftOut(self::SOFT_CREDITS);
        }

        if (! isset(self::KINDS[$type])) {
            return Mapped::leftOut(self::LOG_ENTRIES);
        }

        // A logged email stands alone. One that belongs to a message or a mailing was sent to a list of people.
        if ($about === 'message' || $about === 'mail_piece') {
            return Mapped::leftOut(self::MAILINGS);
        }

        [$kind, $called] = self::KINDS[$type];

        // The reference gives an activity's data as text, and takes a note and a subject when one is written.
        $data = $activity->record('data');
        $text = $data?->text('note') ?? $activity->text('data');
        $subject = $data?->text('subject') ?? '';

        if ($text === '' && $subject === '') {
            return Mapped::leftOut(self::EMPTY);
        }

        $author = $activity->record('created_by');
        $name = $author === null ? '' : trim("{$author->text('first_name')} {$author->text('last_name')}");
        $occurredOn = $activity->day('occurred_at');

        return new Mapped([[
            'legacy_id' => $activity->id('id') === '' ? '' : 'A-'.$activity->id('id'),
            'constituent_legacy_id' => $contactId,
            'occurred_on' => $occurredOn !== '' ? $occurredOn : $activity->day('created_at'),
            'type' => $kind,
            'subject' => mb_substr($subject !== '' ? $subject : $called, 0, 255),
            'body' => implode("\n\n", array_filter([$name === '' ? '' : "Written in Givebutter by {$name}.", $text], fn (string $part): bool => $part !== '')),
        ]]);
    }

    /**
     * The note kept on a contact's own record. Givebutter gives it no date
     * and no author, so it is dated the day the contact was last changed,
     * and says so.
     */
    public function contactNote(Record $contact): Mapped
    {
        $note = $contact->text('note');

        if ($note === '') {
            return new Mapped;
        }

        $changedOn = $contact->day('updated_at');

        return new Mapped([[
            'legacy_id' => 'N-'.$contact->id('id'),
            'constituent_legacy_id' => $contact->id('id'),
            'occurred_on' => $changedOn !== '' ? $changedOn : $contact->day('created_at'),
            'type' => 'note',
            'subject' => 'Note on the contact in Givebutter',
            'body' => "As it stood when the contact was last changed. Givebutter does not say who wrote it, or when.\n\n{$note}",
        ]]);
    }
}
