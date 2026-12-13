<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Models\User;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Password;

/**
 * Where someone who has forgotten their password asks for a link to choose
 * a new one. The answer is the same whether or not the address has an
 * account, so the page says nothing about who has one.
 */
final class RequestPasswordReset extends BaseRequestPasswordReset
{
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
