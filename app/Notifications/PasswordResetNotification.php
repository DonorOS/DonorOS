<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Services\Organization\OrganizationSettingsService;
use Filament\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The email with the link where a user chooses a new password, set as the
 * workspace's other mail is.
 *
 * It waits on the queue with its link, which is all that is needed to set
 * the password. The job is therefore stored encrypted, in `jobs` and in
 * `failed_jobs` alike, so that reading the database is not enough to use it.
 */
final class PasswordResetNotification extends ResetPassword implements ShouldBeEncrypted
{
    /**
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        $organization = app(OrganizationSettingsService::class)->current()->name;

        return (new MailMessage)
            ->subject("Choose a new password for {$organization} on DonorOS")
            ->view(['mail.password-reset', 'mail.password-reset-text'], [
                'name' => $notifiable->name,
                'organization' => $organization,
                'url' => $this->url,
                'minutes' => (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60),
            ]);
    }
}
