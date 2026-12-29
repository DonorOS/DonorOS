<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * Whether the installation sends email. Until it has a mail provider, a
 * message is only written to a log, and reaches nobody.
 */
final class OutgoingMail
{
    /**
     * Mailers that deliver nothing to a person.
     */
    private const array MAILERS_THAT_SEND_NOTHING = ['log', 'array'];

    public function isSetUp(): bool
    {
        return ! in_array(config('mail.default'), self::MAILERS_THAT_SEND_NOTHING, true);
    }
}
