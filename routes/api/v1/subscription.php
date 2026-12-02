<?php

use App\Http\Controllers\Api\V1\Shop\SubscriptionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop/subscription')->group(function (): void {
    Route::get('/', [SubscriptionController::class, 'show']);
    Route::get('/plans', [SubscriptionController::class, 'plans']);
    Route::post('/subscribe', [SubscriptionController::class, 'subscribe'])
        ->middleware('throttle:10,1');
    Route::post('/cancel', [SubscriptionController::class, 'cancel']);
});
