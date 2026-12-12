<?php

declare(strict_types=1);

use App\Http\Controllers\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

// The DonorOS workspace is served by the Filament panel mounted at "/"
// (see App\Providers\Filament\AppPanelProvider). Public, non-panel routes go here.

// A payment gateway posts its events here. The request carries no session
// and no CSRF token: its signature is what is verified.
Route::post('/webhooks/{provider}', PaymentWebhookController::class)
    ->withoutMiddleware('web')
    ->name('webhooks.payments');
