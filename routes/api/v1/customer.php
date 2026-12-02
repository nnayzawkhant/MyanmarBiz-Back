<?php

use App\Http\Controllers\Api\V1\Shop\CustomerController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant', 'subscription:feature,crm'])->prefix('shop/customers')->group(function () {
    Route::get('/summary', [CustomerController::class, 'summary']);
    Route::get('/', [CustomerController::class, 'index']);
    Route::post('/', [CustomerController::class, 'store']);
    Route::get('/{customer}/addresses', [CustomerController::class, 'addresses'])->whereNumber('customer');
    Route::post('/{customer}/addresses', [CustomerController::class, 'storeAddress'])->whereNumber('customer');
    Route::put('/{customer}/addresses/{address}', [CustomerController::class, 'updateAddress'])
        ->whereNumber('customer')->whereNumber('address');
    Route::delete('/{customer}/addresses/{address}', [CustomerController::class, 'destroyAddress'])
        ->whereNumber('customer')->whereNumber('address');
    Route::get('/{customer}/tags', [CustomerController::class, 'tags'])->whereNumber('customer');
    Route::post('/{customer}/tags', [CustomerController::class, 'storeTag'])->whereNumber('customer');
    Route::put('/{customer}/tags/{tag}', [CustomerController::class, 'updateTag'])
        ->whereNumber('customer')->whereNumber('tag');
    Route::delete('/{customer}/tags/{tag}', [CustomerController::class, 'destroyTag'])
        ->whereNumber('customer')->whereNumber('tag');
    Route::get('/{customer}/notes', [CustomerController::class, 'notes'])->whereNumber('customer');
    Route::post('/{customer}/notes', [CustomerController::class, 'storeNote'])->whereNumber('customer');
    Route::delete('/{customer}/notes/{note}', [CustomerController::class, 'destroyNote'])
        ->whereNumber('customer')->whereNumber('note');
    Route::get('/{customer}', [CustomerController::class, 'show'])->whereNumber('customer');
    Route::put('/{customer}', [CustomerController::class, 'update'])->whereNumber('customer');
});
