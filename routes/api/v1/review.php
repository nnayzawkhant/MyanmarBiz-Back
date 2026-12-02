<?php

use App\Http\Controllers\Api\V1\StorefrontProductReviewController;
use Illuminate\Support\Facades\Route;

Route::middleware('domain')->prefix('storefront/products/{slug}/reviews')->group(function (): void {
    Route::get('/', [StorefrontProductReviewController::class, 'index'])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*');
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/eligibility', [StorefrontProductReviewController::class, 'eligibility'])
            ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*');
        Route::post('/', [StorefrontProductReviewController::class, 'store'])
            ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*');
    });
});
