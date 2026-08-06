<?php

use App\Http\Controllers\Api\MpesaCallbackController;
use App\Http\Controllers\Api\MpesaController;
use Illuminate\Support\Facades\Route;

Route::prefix('mpesa')->name('mpesa.')->group(function () {
    Route::post('stk-push', [MpesaController::class, 'stkPush'])->name('stk-push');
    Route::get('stk-query/{checkoutRequestId}', [MpesaController::class, 'stkQuery'])->name('stk-query');

    // Local-only read, safe to poll frequently from the browser.
    Route::get('status/{checkoutRequestId}', [MpesaController::class, 'status'])->name('status');

    // Safaricom sends no CSRF token or credentials, so this route must stay
    // free of auth middleware. The api group is stateless and CSRF exempt.
    Route::post('callback', [MpesaCallbackController::class, 'stkCallback'])->name('callback');
});
