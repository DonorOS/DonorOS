<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mail;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * A mail provider that refuses every message, as one does whose account is
 * suspended or whose sender is not verified.
 */
final class RefusingTransport extends AbstractTransport
{
    public const string REFUSAL = '550 The message was refused.';

    protected function doSend(SentMessage $message): void
    {
        throw new TransportException(self::REFUSAL);
    }

    public function __toString(): string
    {
        return 'refusing';
    }
}
