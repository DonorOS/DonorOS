<?php

declare(strict_types=1);

use App\Http\Controllers\GivingPageController;
use App\Http\Controllers\GivingThanksController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\SetupController;
use Illuminate\Support\Facades\Route;

// The DonorOS workspace is served by the Filament panel mounted at "/"
// (see App\Providers\Filament\AppPanelProvider). Public, non-panel routes go here.

// A payment gateway posts its events here. The request carries no session
// and no CSRF token: its signature is what is verified.
Route::post('/webhooks/{provider}', PaymentWebhookController::class)
    ->withoutMiddleware('web')
    ->name('webhooks.payments');

// The pages anyone can open without signing in. Reading is limited
// loosely, and submitting a form closely.
Route::middleware('throttle:public-pages')->group(function (): void {
    // First-run setup, open until someone has an account. After that the
    // page sends visitors to sign in, and the form answers 404.
    Route::get('/setup', [SetupController::class, 'show'])->name('setup');
    Route::post('/setup', [SetupController::class, 'store'])
        ->middleware('throttle:public-forms')
        ->name('setup.complete');

    // An invited user chooses their password here. The address is signed,
    // and the controller answers one that is not with a closed invitation.
    Route::get('/invitation/{user}', [InvitationController::class, 'show'])->name('invitation.show');
    Route::post('/invitation/{user}', [InvitationController::class, 'store'])
        ->middleware('throttle:public-forms')
        ->name('invitation.accept');

    // Giving pages. The default page answers at /give, and each page at its
    // own address. Submitting one sends the donor to the gateway to pay.
    Route::get('/give', [GivingPageController::class, 'show'])->name('giving.default');
    Route::get('/give/{slug}', [GivingPageController::class, 'show'])->name('giving.show');
    Route::post('/give/{slug}', [GivingPageController::class, 'store'])
        ->middleware('throttle:public-forms')
        ->name('giving.checkout');
    Route::get('/give/{slug}/thank-you', GivingThanksController::class)->name('giving.thanks');
});
