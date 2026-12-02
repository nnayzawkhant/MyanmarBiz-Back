<?php

use App\Http\Controllers\Api\V1\Shop\ProductBundleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop/bundles')->group(function (): void {
    Route::get('/', [ProductBundleController::class, 'index']);
    Route::post('/', [ProductBundleController::class, 'store']);
    Route::get('/{bundle}', [ProductBundleController::class, 'show'])->whereNumber('bundle');
    Route::put('/{bundle}', [ProductBundleController::class, 'update'])->whereNumber('bundle');
    Route::delete('/{bundle}', [ProductBundleController::class, 'destroy'])->whereNumber('bundle');
});
