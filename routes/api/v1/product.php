<?php

use App\Http\Controllers\Api\V1\Shop\ProductController;
use App\Http\Controllers\Api\V1\Shop\ProductVariantController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop/products')->group(function () {
    Route::get('/', [ProductController::class, 'index']);
    Route::post('/', [ProductController::class, 'store'])->middleware('subscription:limit,products_limit');
    Route::get('/{product}/variants', [ProductVariantController::class, 'index'])
        ->whereNumber('product');
    Route::post('/{product}/variants', [ProductVariantController::class, 'store'])
        ->whereNumber('product');
    Route::put('/{product}/variants/{variant}', [ProductVariantController::class, 'update'])
        ->whereNumber('product')
        ->whereNumber('variant');
    Route::delete('/{product}/variants/{variant}', [ProductVariantController::class, 'destroy'])
        ->whereNumber('product')
        ->whereNumber('variant');
    Route::get('/{product}', [ProductController::class, 'show'])->whereNumber('product');
    Route::put('/{product}', [ProductController::class, 'update'])->whereNumber('product');
    Route::delete('/{product}', [ProductController::class, 'destroy'])->whereNumber('product');
});
