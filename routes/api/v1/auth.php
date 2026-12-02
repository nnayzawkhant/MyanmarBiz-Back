<?php

use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Shop\ShopStaffController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/register', [AuthController::class, 'register'])
    ->middleware('throttle:5,1');
Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:6,1');
Route::post('/auth/staff-invitations/accept', [ShopStaffController::class, 'acceptInvitation'])
    ->middleware('throttle:10,1');
Route::post('/auth/password/reset', [ShopStaffController::class, 'resetPassword'])
    ->middleware('throttle:5,1');

Route::middleware('auth:sanctum')->prefix('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);
    Route::put('/password', [AuthController::class, 'changePassword'])
        ->middleware('throttle:5,1');
});
