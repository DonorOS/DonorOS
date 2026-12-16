<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\InteractionType;
use App\Models\ImportRun;
use App\Services\Imports\Data\ParsedRow;
use Carbon\CarbonImmutable;

/**
 * Reads one row of a file of notes: what was said, when, and what kind of
 * contact it was. Whom it is about is found afterwards, by
 * `ImportMatcher`.
 */
final class NoteRowInterpreter
{
    private const int LEGACY_ID_LIMIT = 255;

    private const int SUBJECT_LIMIT = 255;

    /**
     * What a file may call each kind of contact, as the names are
     * compared. A task is not history, and is not imported.
     */
    private const array TYPES = [
        'call' => InteractionType::Call, 'phone' => InteractionType::Call, 'phonecall' => InteractionType::Call,
        'telephone' => InteractionType::Call,
        'email' => InteractionType::Email,
        'meeting' => InteractionType::Meeting, 'visit' => InteractionType::Meeting, 'inperson' => InteractionType::Meeting,
        'note' => InteractionType::Note, 'notes' => InteractionType::Note, 'memo' => InteractionType::Note,
        'comment' => InteractionType::Note, 'general' => InteractionType::Note, 'other' => InteractionType::Note,
    ];

    public function __construct(
        private readonly ImportValueParser $parser,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field. Blank is an empty string.
     */
    public function interpret(array $fields, ImportRun $run): ParsedRow
    {
        $issues = [];
        $field = fn (string $key): ?string => ($fields[$key] ?? '') === '' ? null : $fields[$key];

        $subject = $field('subject');
        $body = $field('body');
        $email = $field('email');
        $constituentLegacyId = $field('constituent_legacy_id');

        if ($subject === null && $body === null) {
            $issues[] = 'This row has no note: its subject and its text are both blank.';
        }

        if (mb_strlen((string) $subject) > self::SUBJECT_LIMIT) {
            $issues[] = 'The subject can be at most '.self::SUBJECT_LIMIT.' characters. Put what is longer in the note itself.';
        }

        if ($constituentLegacyId === null && $email === null) {
            $issues[] = 'This row does not say whom the note is about: it has no legacy ID and no email address.';
        }

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $issues[] = "\"{$email}\" is not an email address.";
        }

        if (mb_strlen((string) $field('legacy_id')) > self::LEGACY_ID_LIMIT || mb_strlen((string) $constituentLegacyId) > self::LEGACY_ID_LIMIT) {
            $issues[] = 'A legacy ID can be at most '.self::LEGACY_ID_LIMIT.' characters.';
        }

        return new ParsedRow([
            'legacy_id' => $field('legacy_id'),
            'constituent_legacy_id' => $constituentLegacyId,
            'email' => $email === null ? null : mb_strtolower($email),
            'first_name' => $field('first_name'),
            'last_name' => $field('last_name'),
            'occurred_on' => $this->date($field('occurred_on'), $run, $issues),
            'type' => $this->type($field('type'), $issues)->value,
            'subject' => $subject,
            'body' => $body,
        ], $issues);
    }

    /**
     * @param  list<string>  $issues
     */
    private function date(?string $value, ImportRun $run, array &$issues): ?string
    {
        if ($value === null) {
            $issues[] = 'This row has no date.';

            return null;
        }

        $date = $this->parser->date($value, $run->dateOrder());

        if ($date === null) {
            $issues[] = "\"{$value}\" is not a date DonorOS can read. Write it as 3/15/2024 or 2024-03-15.";
        } elseif ($date > CarbonImmutable::now()->toDateString()) {
            $issues[] = 'The date is in the future.';

            return null;
        }

        return $date;
    }

    /**
     * A row that does not say is a note.
     *
     * @param  list<string>  $issues
     */
    private function type(?string $value, array &$issues): InteractionType
    {
        if ($value === null) {
            return InteractionType::Note;
        }

        $type = self::TYPES[$this->parser->key($value)] ?? null;

        if ($type === null) {
            $issues[] = "\"{$value}\" is not a kind of contact DonorOS knows. Use call, email, meeting, or note, or leave the column out and every row comes in as a note.";
        }

        return $type ?? InteractionType::Note;
    }
}
