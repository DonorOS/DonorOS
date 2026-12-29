<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Services\Auth\SignInAttempts;
use App\Services\Demo\DemoMode;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The workspace's sign-in page.
 *
 * On a public demo it is a choice of roles, which `App\Livewire\DemoSignIn`
 * lists. An email address and a password are asked for only by someone who
 * opens that part of the page, since a visitor has neither.
 */
final class Login extends BaseLogin
{
    /**
     * Sign in, unless too much has been tried against the address. The page
     * answers as it does for a visitor who tries too often, whether or not
     * the address has an account. The same holds for the codes tried at the
     * second step.
     */
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $attempts = app(SignInAttempts::class);
        $email = is_string($this->data['email'] ?? null) ? $this->data['email'] : '';

        // The second step has a count of its own: a code is six digits,
        // and whoever is guessing already has the password.
        if ($this->isSubmittingMultiFactorChallenge()) {
            if ($attempts->tooManyCodes($email)) {
                $this->getRateLimitedNotification(new TooManyRequestsException(
                    self::class,
                    'authenticate',
                    request()->ip(),
                    $attempts->secondsUntilCodeAllowed($email),
                ))?->send();

                return null;
            }

            $attempts->recordCode($email);

            $response = parent::authenticate();

            if (Filament::auth()->check()) {
                $attempts->clear($email);
            }

            return $response;
        }

        if ($attempts->tooMany($email)) {
            $this->getRateLimitedNotification(new TooManyRequestsException(
                self::class,
                'authenticate',
                request()->ip(),
                $attempts->secondsUntilAllowed($email),
            ))?->send();

            return null;
        }

        $attempts->record($email);

        $response = parent::authenticate();

        if (Filament::auth()->check()) {
            $attempts->clear($email);
        }

        return $response;
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return $this->isDemo() ? 'Choose a role to explore' : parent::getHeading();
    }

    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        return $this->isDemo()
            ? 'This is a working copy of DonorOS with the records of a made-up nonprofit. Pick whoever is closest to your own job. There is no password.'
            : parent::getSubheading();
    }

    #[Unexposed]
    public function getMaxContentWidth(): Width|string|null
    {
        return $this->isDemo() ? Width::TwoExtraLarge : parent::getMaxContentWidth();
    }

    #[Unexposed]
    public function getFormContentComponent(): Component
    {
        $form = parent::getFormContentComponent();

        if (! $this->isDemo()) {
            return $form;
        }

        return Section::make('Sign in with an email address')
            ->description('For an account made on this demo.')
            ->schema([$form])
            ->compact()
            ->collapsed();
    }

    /**
     * The field takes the cursor only where it is what the page is for.
     */
    protected function getEmailFormComponent(): Component
    {
        $email = parent::getEmailFormComponent();

        return $email instanceof TextInput ? $email->autofocus(! $this->isDemo()) : $email;
    }

    private function isDemo(): bool
    {
        return app(DemoMode::class)->isEnabled();
    }
}
