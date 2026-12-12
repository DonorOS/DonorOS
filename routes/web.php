<?php

declare(strict_types=1);

use App\Http\Controllers\InvitationController;
use App\Http\Controllers\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

// The DonorOS workspace is served by the Filament panel mounted at "/"
// (see App\Providers\Filament\AppPanelProvider). Public, non-panel routes go here.

// A payment gateway posts its events here. The request carries no session
// and no CSRF token: its signature is what is verified.
Route::post('/webhooks/{provider}', PaymentWebhookController::class)
    ->withoutMiddleware('web')
    ->name('webhooks.payments');

// An invited user chooses their password here. The address is signed, and
// the controller answers one that is not with a closed invitation.
Route::middleware('throttle:public-forms')->group(function (): void {
    Route::get('/invitation/{user}', [InvitationController::class, 'show'])->name('invitation.show');
    Route::post('/invitation/{user}', [InvitationController::class, 'store'])->name('invitation.accept');
});
