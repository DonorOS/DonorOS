<?php

declare(strict_types=1);

use DonorOS\AuthorizeNet\Http\Controllers\HandOffController;
use DonorOS\AuthorizeNet\Models\Checkout;
use Illuminate\Support\Facades\Route;

// Loaded only while the extension is enabled, and never on a public demo
// (see DonorOS\AuthorizeNet\AuthorizeNetServiceProvider).

// Where a giving page sends a donor on the way to Authorize.net's payment
// page, which is opened by posting a form token.
Route::middleware(['web', 'throttle:public-pages'])->group(function (): void {
    Route::get('/authorize-net/checkout/{reference}', HandOffController::class)
        ->where('reference', Checkout::REFERENCE_PATTERN)
        ->name('authorize-net.checkout');
});
