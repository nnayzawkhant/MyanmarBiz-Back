<?php

use App\Http\Controllers\Api\V1\Shop\ExpenseController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop/expenses')->group(function (): void {
    Route::get('/categories', [ExpenseController::class, 'categories']);
    Route::get('/summary', [ExpenseController::class, 'summary']);
    Route::get('/', [ExpenseController::class, 'index']);
    Route::post('/', [ExpenseController::class, 'store']);
    Route::get('/{expense}', [ExpenseController::class, 'show'])->whereNumber('expense');
    Route::put('/{expense}', [ExpenseController::class, 'update'])->whereNumber('expense');
    Route::delete('/{expense}', [ExpenseController::class, 'destroy'])->whereNumber('expense');
});
