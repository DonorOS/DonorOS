<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Services\Auth\TwoStepSignIn;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;

/**
 * The second steps the sign-in page offers, as `TwoStepSignIn` allows them:
 * an authenticator app, with recovery codes for a lost phone, and a code by
 * email once the installation can send one. A public demo offers neither.
 */
final class TwoStepProviders
{
    /**
     * How many half minutes either side of now an authenticator app's code
     * is taken for: the one before, in case it was typed as it changed, and
     * the one after, for a phone whose clock runs fast. Filament's own
     * eight would take seventeen codes at once.
     */
    public const int CODE_WINDOW = 1;

    /**
     * @return list<MultiFactorAuthenticationProvider>
     */
    public static function offered(): array
    {
        $twoStep = app(TwoStepSignIn::class);

        if (! $twoStep->isOffered()) {
            return [];
        }

        return [
            AppAuthentication::make()->recoverable()->brandName('DonorOS')->codeWindow(self::CODE_WINDOW),
            ...($twoStep->canEmailCodes() ? [EmailAuthentication::make()] : []),
        ];
    }
}
