<?php

use App\Http\Controllers\Api\V1\Shop\PosController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant', 'subscription:feature,pos'])->prefix('shop/pos')->group(function (): void {
    Route::post('/sessions/open', [PosController::class, 'openSession'])->middleware('throttle:10,1');
    Route::get('/sessions', [PosController::class, 'sessions']);
    Route::get('/sessions/current', [PosController::class, 'currentSession']);
    Route::get('/sessions/{session}/cash-movements', [PosController::class, 'cashMovements'])->whereNumber('session');
    Route::post('/sessions/{session}/cash-movements', [PosController::class, 'recordCashMovement'])
        ->whereNumber('session')
        ->middleware('throttle:30,1');
    Route::post('/sessions/{session}/close', [PosController::class, 'closeSession'])
        ->whereNumber('session')
        ->middleware('throttle:10,1');
    Route::post('/sales', [PosController::class, 'createSale'])
        ->middleware(['throttle:30,1', 'subscription:limit,orders_limit']);
    Route::get('/sales', [PosController::class, 'sales']);
    Route::get('/sales/{sale}', [PosController::class, 'showSale'])->whereNumber('sale');
    Route::post('/sales/{sale}/refund', [PosController::class, 'refund'])
        ->whereNumber('sale')
        ->middleware('throttle:10,1');
});
