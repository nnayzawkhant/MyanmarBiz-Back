<?php

use App\Http\Controllers\Api\V1\Shop\InventoryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop/inventory')->group(function () {
    Route::get('/transactions', [InventoryController::class, 'transactions']);
    Route::post('/adjust', [InventoryController::class, 'adjust'])->middleware('throttle:60,1');
    Route::get('/', [InventoryController::class, 'index']);
    Route::get('/{item}', [InventoryController::class, 'show'])->whereNumber('item');
});
