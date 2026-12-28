<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Actions\Users\ResetPasswordAction;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use App\Services\Auth\SignInAttempts;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Filament\Auth\Pages\PasswordReset\ResetPassword as BaseResetPassword;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Password;
use SensitiveParameter;

/**
 * Where a user chooses a new password from the link they were emailed. The
 * password is saved by `ResetPasswordAction`. A link that has expired, was
 * used, or belongs to an account that can no longer sign in is refused in
 * the same words.
 */
final class ResetPassword extends BaseResetPassword
{
    #[Exposed]
    public function resetPassword(): ?PasswordResetResponse
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        if ($this->isResetPasswordRateLimited($this->email)) {
            return null;
        }

        $data = $this->form->getState();
        $wasRefused = false;

        $status = Password::broker(Filament::getAuthPasswordBroker())->reset(
            [
                'email' => $this->email,
                'password' => $data['password'],
                'token' => $this->token,
                fn (Builder $query) => User::constrainToSignIn($query),
            ],
            function (User $user, #[SensitiveParameter] string $password) use (&$wasRefused): void {
                try {
                    app(ResetPasswordAction::class)->handle($user, $password);
                } catch (InvariantViolationException) {
                    $wasRefused = true;

                    return;
                }

                // Whoever was kept out by another person's guesses is let back in.
                app(SignInAttempts::class)->clear($user->email);

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET || $wasRefused) {
            Notification::make()
                ->title('This link can no longer be used')
                ->body('It has expired or was already used. Ask for a new one from the sign-in page.')
                ->danger()
                ->send();

            return null;
        }

        Notification::make()
            ->title('Your password has been changed')
            ->body('Sign in with your new password.')
            ->success()
            ->send();

        return app(PasswordResetResponse::class);
    }
}
