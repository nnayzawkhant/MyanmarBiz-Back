<?php

use App\Http\Controllers\Api\V1\Shop\CategoryController;
use App\Http\Controllers\Api\V1\StorefrontCategoryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop/categories')->group(function () {
    Route::get('/', [CategoryController::class, 'index']);
    Route::post('/', [CategoryController::class, 'store']);
    Route::get('/{category}', [CategoryController::class, 'show'])->whereNumber('category');
    Route::put('/{category}', [CategoryController::class, 'update'])->whereNumber('category');
    Route::delete('/{category}', [CategoryController::class, 'destroy'])->whereNumber('category');
});

Route::get('/storefront/categories', [StorefrontCategoryController::class, 'index'])
    ->middleware('domain');
