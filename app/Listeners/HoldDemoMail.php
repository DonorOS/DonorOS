<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Demo\DemoMode;
use Filament\Notifications\Notification;
use Illuminate\Mail\Events\MessageSending;

/**
 * Keeps a public demo from sending email. Anyone may sign in to a demo and
 * type any address, so a receipt, an invitation, or a password reset link
 * is held back, and the person who asked for it is told once.
 *
 * Outside demo mode it does nothing.
 */
final class HoldDemoMail
{
    /**
     * Set on a request once its visitor has been told.
     */
    private const string TOLD = 'donoros.demo.mail_held';

    public function __construct(
        private readonly DemoMode $demo,
    ) {}

    /**
     * @return false|null False stops the message from being sent.
     */
    public function handle(MessageSending $event): ?bool
    {
        if (! $this->demo->isEnabled()) {
            return null;
        }

        $request = request();

        // A message sent while a request is being answered is announced to
        // whoever made it, once. One sent by a queue worker or a command has
        // no route, and nobody to tell.
        if ($request->route() !== null && ! $request->attributes->has(self::TOLD)) {
            $request->attributes->set(self::TOLD, true);

            Notification::make()
                ->info()
                ->title('No email was sent')
                ->body('The public demo does not send email. Everything else worked as it would.')
                ->send();
        }

        return false;
    }
}
