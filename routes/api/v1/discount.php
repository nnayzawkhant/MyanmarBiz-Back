<?php

use App\Http\Controllers\Api\V1\Shop\DiscountController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop/discounts')->group(function (): void {
    Route::get('/', [DiscountController::class, 'index']);
    Route::post('/', [DiscountController::class, 'store']);
    Route::get('/{discount}', [DiscountController::class, 'show'])->whereNumber('discount');
    Route::put('/{discount}', [DiscountController::class, 'update'])->whereNumber('discount');
    Route::delete('/{discount}', [DiscountController::class, 'destroy'])->whereNumber('discount');
});
