<?php

use App\Http\Controllers\Api\V1\DomainController;
use Illuminate\Support\Facades\Route;

Route::get('/domain/resolve', [DomainController::class, 'resolve'])
    ->middleware('domain');
