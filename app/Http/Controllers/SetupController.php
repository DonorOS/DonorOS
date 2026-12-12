<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Setup\CompleteSetupAction;
use App\Exceptions\InvariantViolationException;
use App\Http\Requests\CompleteSetupRequest;
use App\Models\OrganizationSetting;
use App\Services\Setup\SetupService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * First-run setup: the page a new installation opens on, where the first
 * admin makes their account and describes the organization. It is open
 * only until someone has an account.
 */
final class SetupController extends Controller
{
    public function __construct(
        private readonly SetupService $setup,
    ) {}

    public function show(): Response|RedirectResponse
    {
        if (! $this->setup->isNeeded()) {
            return redirect()->to(Filament::getLoginUrl() ?? '/');
        }

        $months = [];

        foreach (range(1, 12) as $month) {
            $months[$month] = CarbonImmutable::parse(sprintf('2000-%02d-01', $month))->format('F');
        }

        return response()->view('public.setup', [
            'months' => $months,
            'taxStatus' => OrganizationSetting::STANDARD_TAX_STATUS,
        ]);
    }

    public function store(CompleteSetupRequest $request, CompleteSetupAction $complete): RedirectResponse
    {
        abort_unless($this->setup->isNeeded(), 404);

        try {
            $admin = $complete->handle($request->toData());
        } catch (InvariantViolationException $exception) {
            return back()->withInput($request->except(['password', 'password_confirmation']))->withErrors(['setup' => $exception->getMessage()]);
        }

        Auth::login($admin);
        $request->session()->regenerate();

        return redirect()->to('/');
    }
}
