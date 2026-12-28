<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Enums\DemoAccount;
use App\Models\User;
use App\Services\Demo\DemoMode;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * The demo accounts on a public demo's sign-in page. Choosing one signs the
 * visitor in as that account, with no password to type.
 *
 * It is shown only while demo mode is on, and signs no one in otherwise.
 */
final class DemoSignIn extends Component
{
    use WithRateLimiting;

    public function signIn(string $account, DemoMode $demo): void
    {
        abort_unless($demo->isEnabled(), 404);

        $chosen = DemoAccount::tryFrom($account);

        if ($chosen === null) {
            return;
        }

        try {
            $this->rateLimit(10);
        } catch (TooManyRequestsException $exception) {
            Notification::make()
                ->warning()
                ->title('Too many attempts')
                ->body(e("Try again in {$exception->secondsUntilAvailable} seconds."))
                ->send();

            return;
        }

        $user = User::query()->ableToSignIn()->where('email', $chosen->email())->first();

        // The accounts are missing only while the demo's data is reset.
        if ($user === null) {
            Notification::make()
                ->info()
                ->title('The demo is being reset')
                ->body('Its sample data is being put back. Try again in a minute.')
                ->send();

            return;
        }

        Filament::auth()->login($user);

        session()->regenerate();

        $this->redirectIntended(Filament::getUrl() ?? '/');
    }

    public function render(): View
    {
        return view('livewire.demo-sign-in', [
            'accounts' => DemoAccount::cases(),
            'resetHours' => DemoMode::RESET_EVERY_HOURS,
        ]);
    }
}
