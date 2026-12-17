<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Mapping;

/**
 * A Bloomerang note or interaction as a note on a constituent's timeline.
 *
 * Its text begins with who wrote it in Bloomerang, as DonorOS logs an
 * imported note under the person who started the import. A note keeps the
 * ID `N-` and its Bloomerang ID, and an interaction `I-` and its own, as
 * Bloomerang numbers the two apart. A mass email is left out, and only
 * counted: it was sent to many, and tells nothing of one.
 */
final class NoteRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'constituent_legacy_id', 'occurred_on', 'type', 'subject', 'body'];

    public const string MASS_EMAILS = 'mass emails';

    public const string EMPTY = 'notes with no text';

    /**
     * An interaction's channel, and the kind of contact it makes it. Any
     * other is a note, with the channel as its subject.
     */
    private const array KINDS = [
        'Phone' => 'call',
        'Email' => 'email',
        'InPerson' => 'meeting',
    ];

    public function note(Record $note): Mapped
    {
        $text = $note->text('Note');

        if ($text === '') {
            return Mapped::leftOut(self::EMPTY);
        }

        return new Mapped([[
            'legacy_id' => 'N-'.$note->id('Id'),
            'constituent_legacy_id' => $note->id('AccountId'),
            'occurred_on' => $this->dateOf($note),
            'type' => 'note',
            'subject' => '',
            'body' => $this->body($note, [], $text),
        ]]);
    }

    public function interaction(Record $interaction): Mapped
    {
        $channel = $interaction->text('Channel');

        if ($channel === 'MassEmail') {
            return Mapped::leftOut(self::MASS_EMAILS);
        }

        $kind = self::KINDS[$channel] ?? 'note';
        $purpose = $interaction->text('Purpose');
        $subject = $interaction->text('Subject');

        return new Mapped([[
            'legacy_id' => 'I-'.$interaction->id('Id'),
            'constituent_legacy_id' => $interaction->id('AccountId'),
            'occurred_on' => $this->dateOf($interaction),
            'type' => $kind,
            'subject' => mb_substr($subject !== '' ? $subject : ($kind === 'note' && $channel !== '' && $channel !== 'Other' ? $this->words($channel) : ''), 0, 255),
            // An interaction records that contact was made, with or without words of its own.
            'body' => $this->body($interaction, $purpose === '' || $purpose === 'Other' ? [] : ['Purpose: '.$this->words($purpose).'.'], $interaction->text('Note')),
        ]]);
    }

    /**
     * Who wrote it, what else Bloomerang says of it, and its text.
     *
     * @param  list<string>  $lines
     */
    private function body(Record $record, array $lines, string $text): string
    {
        $author = $record->record('AuditTrail')?->text('CreatedName') ?? '';
        $about = implode("\n", [...($author === '' ? [] : ["Written in Bloomerang by {$author}."]), ...$lines]);

        return trim($about.($about !== '' && $text !== '' ? "\n\n" : '').$text);
    }

    /**
     * The day it happened, or the day it was written when it has none.
     */
    private function dateOf(Record $record): string
    {
        return $record->date('Date') !== '' ? $record->date('Date') : ($record->record('AuditTrail')?->date('CreatedDate') ?? '');
    }

    /**
     * A value such as TextMessage as words: Text message.
     */
    private function words(string $value): string
    {
        return ucfirst(mb_strtolower(trim((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $value))));
    }
}
