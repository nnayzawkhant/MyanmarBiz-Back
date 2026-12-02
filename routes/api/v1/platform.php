<?php

use App\Http\Controllers\Api\V1\Platform\AdministrationController;
use App\Http\Controllers\Api\V1\Platform\ProductModerationController;
use App\Http\Controllers\Api\V1\Platform\SubscriptionController;
use App\Http\Controllers\Api\V1\Shop\ShopController;
use App\Http\Controllers\Api\V1\Shop\ShopDomainController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'platform.owner'])->prefix('platform/shops')->group(function () {
    Route::get('/', [ShopController::class, 'index']);
    Route::post('/', [ShopController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/{shop}', [ShopController::class, 'show']);
    Route::put('/{shop}', [ShopController::class, 'update']);
    Route::delete('/{shop}', [ShopController::class, 'destroy']);
    Route::post('/{shop}/activate', [ShopController::class, 'activate']);
    Route::post('/{shop}/suspend', [ShopController::class, 'suspend']);
});

Route::middleware(['auth:sanctum', 'platform.owner'])->prefix('platform')->group(function () {
    Route::get('/dashboard', [AdministrationController::class, 'dashboard']);
    Route::get('/products', [ProductModerationController::class, 'index']);
    Route::delete('/products/{product}', [ProductModerationController::class, 'destroy'])->whereNumber('product');
    Route::get('/users', [AdministrationController::class, 'users']);
    Route::get('/users/{user}', [AdministrationController::class, 'showUser'])->whereNumber('user');
    Route::put('/users/{user}/status', [AdministrationController::class, 'updateUserStatus'])->whereNumber('user');
    Route::post('/users/{user}/roles', [AdministrationController::class, 'assignUserRole'])->whereNumber('user');
    Route::get('/roles', [AdministrationController::class, 'roles']);
    Route::post('/roles', [AdministrationController::class, 'storeRole']);
    Route::put('/roles/{role}', [AdministrationController::class, 'updateRole'])->whereNumber('role');
    Route::delete('/roles/{role}', [AdministrationController::class, 'destroyRole'])->whereNumber('role');
    Route::get('/permissions', [AdministrationController::class, 'permissions']);
    Route::post('/permissions', [AdministrationController::class, 'storePermission']);
    Route::put('/permissions/{permission}', [AdministrationController::class, 'updatePermission'])->whereNumber('permission');
    Route::delete('/permissions/{permission}', [AdministrationController::class, 'destroyPermission'])->whereNumber('permission');
    Route::get('/settings', [AdministrationController::class, 'settings']);
    Route::put('/settings', [AdministrationController::class, 'updateSettings']);
    Route::get('/reports/overview', [AdministrationController::class, 'reports']);
    Route::get('/plans', [SubscriptionController::class, 'plans']);
    Route::post('/plans', [SubscriptionController::class, 'storePlan']);
    Route::put('/plans/{plan}', [SubscriptionController::class, 'updatePlan'])->whereNumber('plan');
    Route::delete('/plans/{plan}', [SubscriptionController::class, 'destroyPlan'])->whereNumber('plan');
    Route::get('/subscriptions', [SubscriptionController::class, 'subscriptions']);
    Route::post('/subscriptions/{subscription}/suspend', [SubscriptionController::class, 'suspendSubscription'])
        ->whereNumber('subscription');
    Route::post('/subscriptions/{subscription}/activate', [SubscriptionController::class, 'activateSubscription'])
        ->whereNumber('subscription');
    Route::get('/subscription-payments', [SubscriptionController::class, 'payments']);
    Route::post('/subscription-payments/{payment}/verify', [SubscriptionController::class, 'verifyPayment'])
        ->whereNumber('payment');
    Route::post('/subscription-payments/{payment}/revert-verification', [SubscriptionController::class, 'revertPaymentVerification'])
        ->whereNumber('payment');
    Route::post('/subscription-payments/{payment}/fail', [SubscriptionController::class, 'failPayment'])
        ->whereNumber('payment');
    Route::get('/domains', [ShopDomainController::class, 'platformIndex']);
    Route::post('/shops/{shop}/domains/subdomain', [ShopDomainController::class, 'provision'])
        ->middleware('throttle:10,1');
    Route::post('/domains/{shopDomain}/approve', [ShopDomainController::class, 'approve']);
    Route::post('/domains/{shopDomain}/reject', [ShopDomainController::class, 'reject']);
    Route::post('/domains/{shopDomain}/activate', [ShopDomainController::class, 'activate']);
    Route::post('/domains/{shopDomain}/suspend', [ShopDomainController::class, 'suspend']);
});
