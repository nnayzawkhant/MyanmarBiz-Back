<?php

use App\Http\Controllers\Api\V1\AuditLogController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant'])->get('/shop/audit-logs', [AuditLogController::class, 'shopIndex']);
Route::middleware('auth:sanctum')->get('/platform/audit-logs', [AuditLogController::class, 'platformIndex']);
