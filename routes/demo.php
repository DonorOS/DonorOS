<?php

declare(strict_types=1);

use App\Http\Controllers\DemoCheckoutController;
use Illuminate\Support\Facades\Route;

// Loaded only while demo mode is on (see App\Providers\DemoModeServiceProvider).

// Where the demo gateway sends a donor in place of a provider's hosted
// checkout. No payment is taken. Completing the page records the gift as a
// gateway's event would.
Route::middleware(['web', 'throttle:public-pages'])->group(function (): void {
    Route::get('/demo/checkout/{session}', [DemoCheckoutController::class, 'show'])
        ->where('session', 'cs_[a-z0-9]{40}')
        ->name('demo.checkout.show');
    Route::post('/demo/checkout/{session}', [DemoCheckoutController::class, 'store'])
        ->where('session', 'cs_[a-z0-9]{40}')
        ->middleware('throttle:public-forms')
        ->name('demo.checkout.complete');
});
