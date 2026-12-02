<?php

use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\Shop\PaymentController as ShopPaymentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['domain', 'auth:sanctum'])->group(function (): void {
    Route::get('/payments', [PaymentController::class, 'index']);
    Route::get('/payments/{payment}', [PaymentController::class, 'show'])->whereNumber('payment');
    Route::post('/orders/{order}/payment-proof', [PaymentController::class, 'submitProof'])
        ->middleware('throttle:10,1')
        ->whereNumber('order');
});

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop/payments')->group(function (): void {
    Route::get('/{payment}', [ShopPaymentController::class, 'show'])->whereNumber('payment');
    Route::get('/{payment}/proof', [ShopPaymentController::class, 'proof'])->whereNumber('payment');
    Route::post('/{payment}/verify', [ShopPaymentController::class, 'verify'])
        ->middleware('throttle:10,1')
        ->whereNumber('payment');
    Route::post('/{payment}/reject', [ShopPaymentController::class, 'reject'])
        ->middleware('throttle:10,1')
        ->whereNumber('payment');
    Route::post('/{payment}/collect-cod', [ShopPaymentController::class, 'collectCashOnDelivery'])
        ->middleware('throttle:10,1')
        ->whereNumber('payment');
});
