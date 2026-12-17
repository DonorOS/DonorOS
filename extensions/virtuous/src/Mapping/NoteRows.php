<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Mapping;

/**
 * A Virtuous contact note as a note on a constituent's timeline.
 *
 * Its text begins with who wrote it in Virtuous, as DonorOS logs an
 * imported note under the person who started the import. Its type is the
 * kind of contact it records, and is kept as its subject when DonorOS has
 * no kind of that name. A private note is left out, and only counted.
 */
final class NoteRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'constituent_legacy_id', 'occurred_on', 'type', 'subject', 'body'];

    public const string PRIVATE = 'private notes';

    public const string EMPTY = 'notes with no text';

    /**
     * Words in a note's type, and the kind of contact each makes it. A type
     * with none is a note.
     */
    private const array KINDS = [
        'call' => 'call',
        'phone' => 'call',
        'voicemail' => 'call',
        'email' => 'email',
        'meeting' => 'meeting',
        'visit' => 'meeting',
        'lunch' => 'meeting',
        'tour' => 'meeting',
        'in person' => 'meeting',
    ];

    /**
     * @param  string  $about  The legacy ID of the constituent it is about.
     */
    public function map(Record $note, string $about): Mapped
    {
        if ($note->flag('isPrivate') === true) {
            return Mapped::leftOut(self::PRIVATE);
        }

        $text = $note->text('note');

        if ($text === '') {
            return Mapped::leftOut(self::EMPTY);
        }

        $type = $note->text('type');
        $kind = $this->kind($type);
        $author = $note->text('createdByUser');

        return new Mapped([[
            'legacy_id' => $note->id('id'),
            'constituent_legacy_id' => $about,
            'occurred_on' => $note->date('noteDate') !== '' ? $note->date('noteDate') : $note->date('createDateTimeUtc'),
            'type' => $kind,
            'subject' => $type === '' || mb_strtolower($type) === $kind ? '' : mb_substr($type, 0, 255),
            'body' => $author === '' ? $text : "Written in Virtuous by {$author}.\n\n{$text}",
        ]]);
    }

    private function kind(string $type): string
    {
        $type = mb_strtolower($type);

        foreach (self::KINDS as $word => $kind) {
            if (str_contains($type, $word)) {
                return $kind;
            }
        }

        return 'note';
    }
}
