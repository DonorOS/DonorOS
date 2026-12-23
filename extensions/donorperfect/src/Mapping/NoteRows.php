<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Mapping;

/**
 * A DonorPerfect contact, or the narrative on a donor's record, as a note
 * on a constituent's timeline.
 *
 * Its text begins with who made the contact, as DonorOS logs an imported
 * note under the person who started the import. A contact keeps the ID `C-`
 * and its own number, and a narrative `D-` and its donor's.
 *
 * DonorPerfect adds a contact with no words to everyone a mailing went to,
 * and keeps work still to be done among the contacts. Neither says that
 * something happened between two people, and both are counted.
 */
final class NoteRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'constituent_legacy_id', 'occurred_on', 'type', 'subject', 'body'];

    public const string EMPTY = 'contacts with no comment, such as mailings';

    public const string TO_DO = 'contacts still to be done';

    /**
     * @param  array<string, string>  $activities  What each ACTIVITY_CODE means, by the code in capitals.
     */
    public function contact(Record $contact, array $activities = []): Mapped
    {
        $code = $contact->text('activity_code');
        $activity = $contact->text('activity_code_descr') !== '' ? $contact->text('activity_code_descr') : ($activities[mb_strtoupper($code)] ?? $code);
        $comment = $contact->text('comment');

        if ($contact->text('due_date') !== '' && $contact->text('completed_date') === '') {
            return Mapped::leftOut(self::TO_DO);
        }

        if ($comment === '') {
            return Mapped::leftOut(self::EMPTY);
        }

        $by = $contact->text('by_whom_descr') !== '' ? $contact->text('by_whom_descr') : $contact->text('by_whom');

        return new Mapped([[
            'legacy_id' => 'C-'.$contact->id('contact_id'),
            'constituent_legacy_id' => $contact->id('donor_id'),
            'occurred_on' => $contact->date('contact_date') !== '' ? $contact->date('contact_date') : $contact->date('completed_date'),
            'type' => Codes::contact($code, $activity),
            'subject' => mb_substr($activity, 0, 255),
            'body' => ($by === '' ? '' : "Recorded in DonorPerfect by {$by}.\n\n").$comment,
        ]]);
    }

    public function narrative(Record $donor): Mapped
    {
        $narrative = $donor->text('narrative');

        if ($narrative === '') {
            return new Mapped([]);
        }

        return new Mapped([[
            'legacy_id' => 'D-'.$donor->id('donor_id'),
            'constituent_legacy_id' => $donor->id('donor_id'),
            // DonorPerfect does not date a narrative. The day its record last changed is the latest it can be from.
            'occurred_on' => $donor->date('modified_date') !== '' ? $donor->date('modified_date') : $donor->date('created_date'),
            'type' => 'note',
            'subject' => 'Narrative from DonorPerfect',
            'body' => $narrative,
        ]]);
    }
}
