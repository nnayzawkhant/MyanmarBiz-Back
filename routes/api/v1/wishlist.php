<?php

use App\Http\Controllers\Api\V1\StorefrontWishlistController;
use Illuminate\Support\Facades\Route;

Route::middleware(['domain', 'auth:sanctum'])->prefix('storefront/wishlist')->group(function (): void {
    Route::get('/', [StorefrontWishlistController::class, 'index']);
    Route::post('/items', [StorefrontWishlistController::class, 'store']);
    Route::delete('/items/{item}', [StorefrontWishlistController::class, 'destroy'])
        ->whereNumber('item');
});
