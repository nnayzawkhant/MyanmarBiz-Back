<?php

use App\Http\Controllers\Api\V1\StorefrontCheckoutController;
use Illuminate\Support\Facades\Route;

Route::middleware(['domain', 'auth:sanctum'])->prefix('storefront')->group(function (): void {
    Route::get('/checkout', [StorefrontCheckoutController::class, 'show']);
    Route::post('/checkout', [StorefrontCheckoutController::class, 'store'])
        ->middleware('subscription:limit,orders_limit');
    Route::post('/addresses', [StorefrontCheckoutController::class, 'storeAddress']);
    Route::put('/addresses/{address}', [StorefrontCheckoutController::class, 'updateAddress'])
        ->whereNumber('address');
});
