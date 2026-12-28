<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GivingPages\StartGivingCheckoutAction;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\Ability;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Http\Requests\StartGivingCheckoutRequest;
use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\GivingPages\GivingPageService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * The public giving pages. A page shows its form and sends the donor to the
 * gateway to pay. The gift itself is recorded from the gateway's event, not
 * from anything here.
 */
final class GivingPageController extends Controller
{
    public function __construct(
        private readonly GivingPageService $pages,
        private readonly OrganizationSettingsService $settings,
    ) {}

    public function show(Request $request, StartGivingCheckoutAction $checkout, PaymentGateway $gateway, MoneyService $money, DemoMode $demo, ?string $slug = null): Response
    {
        $page = $this->pages->find($slug);

        if ($page === null || (! $page->is_published && ! $this->mayPreview($request))) {
            return $this->unavailable();
        }

        $funds = $this->pages->fundsOffered($page);
        $settings = $this->settings->current();
        $currency = $settings->currency;

        // The amount chosen when the page opens: what was chosen before, or
        // the second amount offered. The fee shown beside it is for that.
        $presets = $page->preset_amounts;
        $before = $request->old('amount');
        $chosen = is_string($before) ? $before : (string) ($presets[1] ?? $presets[0] ?? StartGivingCheckoutRequest::OTHER_AMOUNT);
        $typed = $request->old('custom_amount');
        $chosenCents = match (true) {
            ctype_digit($chosen) && strlen($chosen) <= 9 => (int) $chosen,
            is_string($typed) && $money->isValid($typed) => $money->toCents($typed),
            default => 0,
        };

        return response()->view('public.giving.show', [
            'page' => $page,
            'organization' => $settings->name,
            'symbol' => Str::before($money->format(0, $currency), '0'),
            'amounts' => array_combine($presets, array_map(fn (int $cents): string => $money->formatCompact($cents, $currency), $presets)),
            'chosen' => $chosen,
            'fee' => $money->format($checkout->feeFor($chosenCents), $currency),
            'funds' => $funds,
            'suggestedFund' => $this->pages->suggestedFund($funds),
            'isAccepting' => $this->pages->isAcceptingGifts() && $funds->isNotEmpty(),
            'isPreview' => ! $page->is_published,
            'wasCanceled' => $request->boolean('canceled'),
            'fees' => $gateway->feeSchedule(),
            'gateway' => $gateway->label(),
            'isDemo' => $demo->isEnabled(),
        ]);
    }

    public function store(StartGivingCheckoutRequest $request, StartGivingCheckoutAction $checkout, string $slug): Response|RedirectResponse
    {
        $page = $this->pages->find($slug);

        if ($page === null || ! $page->is_published) {
            return $this->unavailable();
        }

        try {
            $session = $checkout->handle($page, $request->toData());
        } catch (InvariantViolationException $exception) {
            return back()->withInput()->withErrors(['gift' => $exception->getMessage()]);
        } catch (GatewayUnavailableException $exception) {
            report($exception);

            return back()->withInput()->with('giving_unavailable', true);
        }

        return redirect()->away($session->url);
    }

    /**
     * Staff who keep giving pages may look at one before it is published.
     */
    private function mayPreview(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->allows(Ability::ManageCampaignsAndFunds);
    }

    private function unavailable(): Response
    {
        return response()->view('public.giving.unavailable', [
            'organization' => $this->settings->current()->name,
        ], 404);
    }
}
