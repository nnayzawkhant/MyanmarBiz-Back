<?php

use App\Http\Controllers\Api\V1\StorefrontCartController;
use Illuminate\Support\Facades\Route;

Route::middleware(['domain', 'auth:sanctum'])->prefix('storefront')->group(function (): void {
    Route::get('/cart', [StorefrontCartController::class, 'show']);
    Route::post('/cart/items', [StorefrontCartController::class, 'store']);
    Route::put('/cart/items/{item}', [StorefrontCartController::class, 'update'])
        ->whereNumber('item');
    Route::delete('/cart/items/{item}', [StorefrontCartController::class, 'destroyItem'])
        ->whereNumber('item');
    Route::delete('/cart', [StorefrontCartController::class, 'destroy']);
});
