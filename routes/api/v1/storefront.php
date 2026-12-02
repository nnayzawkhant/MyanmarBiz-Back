<?php

use App\Http\Controllers\Api\V1\StorefrontProductController;
use Illuminate\Support\Facades\Route;

Route::middleware('domain')->prefix('storefront')->group(function () {
    Route::get('/products', [StorefrontProductController::class, 'index']);
    Route::get('/products/{slug}', [StorefrontProductController::class, 'show'])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*');
});
