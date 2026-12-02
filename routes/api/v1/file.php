<?php

use App\Http\Controllers\Api\V1\FileController;
use Illuminate\Support\Facades\Route;

Route::post('/files', [FileController::class, 'store'])
    ->middleware(['auth:sanctum', 'throttle:20,1']);
Route::get('/files/{file}', [FileController::class, 'show'])
    ->whereNumber('file');
Route::get('/files/{file}/thumbnail', [FileController::class, 'thumbnail'])
    ->whereNumber('file');
Route::delete('/files/{file}', [FileController::class, 'destroy'])
    ->middleware('auth:sanctum')
    ->whereNumber('file');
