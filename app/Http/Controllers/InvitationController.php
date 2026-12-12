<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Users\AcceptInvitationAction;
use App\Exceptions\InvariantViolationException;
use App\Http\Requests\AcceptInvitationRequest;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Users\InvitationLinkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * Where an invited user chooses their password. The address is signed: one
 * that was altered, has expired, was sent before the latest, or was already
 * used shows that the invitation is closed, and nothing else.
 */
final class InvitationController extends Controller
{
    public function __construct(
        private readonly InvitationLinkService $links,
    ) {}

    public function show(Request $request, User $user, OrganizationSettingsService $settings): Response
    {
        if (! $this->isOpen($request, $user)) {
            return $this->closed();
        }

        return response()->view('public.invitation', [
            'user' => $user,
            'organization' => $settings->current()->name,
            'action' => $request->fullUrl(),
        ]);
    }

    public function store(AcceptInvitationRequest $request, User $user, AcceptInvitationAction $accept): Response|RedirectResponse
    {
        if (! $this->isOpen($request, $user)) {
            return $this->closed();
        }

        try {
            $user = $accept->handle($user, $request->string('password')->toString());
        } catch (InvariantViolationException) {
            return $this->closed();
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->to('/');
    }

    private function isOpen(Request $request, User $user): bool
    {
        return $request->hasValidSignature()
            && $user->isActive()
            && $this->links->isCurrent($user, $request->query('sent'));
    }

    private function closed(): Response
    {
        return response()->view('public.invitation-closed', status: 403);
    }
}
