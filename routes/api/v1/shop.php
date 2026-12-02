<?php

use App\Http\Controllers\Api\V1\Shop\OrderController as ShopOrderController;
use App\Http\Controllers\Api\V1\Shop\ShopController;
use App\Http\Controllers\Api\V1\Shop\ShopDomainController;
use App\Http\Controllers\Api\V1\Shop\ShopStaffController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->prefix('shop')->group(function () {
    Route::get('/', [ShopController::class, 'current']);
    Route::put('/', [ShopController::class, 'updateCurrent']);
    Route::get('/settings', [ShopController::class, 'settings']);
    Route::put('/settings', [ShopController::class, 'updateSettings']);
    Route::get('/staff', [ShopStaffController::class, 'index']);
    Route::get('/staff/roles', [ShopStaffController::class, 'roles']);
    Route::get('/staff/{user}', [ShopStaffController::class, 'show'])->whereNumber('user');
    Route::post('/staff', [ShopStaffController::class, 'invite'])->middleware('throttle:10,1');
    Route::put('/staff/{user}', [ShopStaffController::class, 'update'])->whereNumber('user');
    Route::put('/staff/{user}/status', [ShopStaffController::class, 'updateStatus'])->whereNumber('user');
    Route::post('/staff/{user}/invitation', [ShopStaffController::class, 'resendInvitation'])
        ->whereNumber('user')->middleware('throttle:5,1');
    Route::delete('/staff/{user}/invitation', [ShopStaffController::class, 'cancelInvitation'])->whereNumber('user');
    Route::post('/staff/{user}/password-reset', [ShopStaffController::class, 'sendPasswordReset'])
        ->whereNumber('user')->middleware('throttle:5,1');
    Route::get('/domains', [ShopDomainController::class, 'index']);
    Route::post('/domains', [ShopDomainController::class, 'store'])
        ->middleware(['throttle:5,1', 'subscription:feature,custom_domain']);
    Route::post('/domains/{shopDomain}/verify', [ShopDomainController::class, 'verify'])
        ->middleware(['throttle:10,1', 'subscription:feature,custom_domain']);
    Route::get('/orders', [ShopOrderController::class, 'index']);
    Route::get('/orders/{order}', [ShopOrderController::class, 'show'])->whereNumber('order');
    Route::put('/orders/{order}/status', [ShopOrderController::class, 'updateStatus'])->whereNumber('order');
});
