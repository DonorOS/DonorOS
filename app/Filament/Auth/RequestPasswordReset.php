<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Models\User;
use App\Services\Demo\DemoMode;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Password;

/**
 * Where someone who has forgotten their password asks for a link to choose
 * a new one. The answer is the same whether or not the address has an
 * account, so the page says nothing about who has one.
 *
 * A public demo sends no email, so it sends no link and says so.
 */
final class RequestPasswordReset extends BaseRequestPasswordReset
{
    #[Exposed]
    public function request(): void
    {
        if (! app(DemoMode::class)->isEnabled()) {
            parent::request();

            return;
        }

        $this->form->getState();

        Notification::make()
            ->info()
            ->title('No email was sent')
            ->body('The public demo does not send email. Choose a role on the sign-in page instead.')
            ->send();

        $this->form->fill();
    }

    /**
     * Only someone who could sign in is sent a link: not a deactivated
     * account, and not one still waiting on its invitation.
     *
     * @param  array<string, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected function getCredentialsFromFormData(array $data): array
    {
        return [
            'email' => $data['email'],
            fn (Builder $query) => User::constrainToSignIn($query),
        ];
    }

    protected function getFailureNotification(string $status): ?Notification
    {
        return $status === Password::INVALID_USER
            ? $this->getSentNotification(Password::RESET_LINK_SENT)
            : parent::getFailureNotification($status);
    }

    protected function getSentNotification(string $status): Notification
    {
        return Notification::make()
            ->title('Check your email')
            ->body('If that address has an account that can sign in, a link to choose a new password is on its way.')
            ->success();
    }
}
