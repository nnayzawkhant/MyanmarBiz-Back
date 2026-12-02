<?php

use App\Http\Controllers\Api\V1\NotificationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
});

Route::middleware(['domain', 'auth:sanctum'])->prefix('customer')->group(function (): void {
    Route::get('/notifications', [NotificationController::class, 'customerIndex']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'customerUnreadCount']);
    Route::post('/notifications/read-all', [NotificationController::class, 'customerMarkAllRead']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'customerMarkRead']);
});
