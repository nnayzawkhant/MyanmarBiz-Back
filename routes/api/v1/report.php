<?php

use App\Http\Controllers\Api\V1\Shop\ReportingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant', 'subscription:feature,reports'])
    ->prefix('shop/reports')
    ->group(function (): void {
        Route::post('/exports', [ReportingController::class, 'export'])
            ->middleware('throttle:10,1');
        Route::get('/exports/{export}', [ReportingController::class, 'exportStatus'])
            ->whereNumber('export');
        Route::get('/profit', [ReportingController::class, 'profit'])->middleware('subscription:feature,advanced_reports');
        Route::get('/profit-loss', [ReportingController::class, 'profit'])->middleware('subscription:feature,advanced_reports');
        Route::get('/products', [ReportingController::class, 'show'])
            ->defaults('report', 'products')
            ->middleware('subscription:feature,advanced_reports');
        Route::get('/categories', [ReportingController::class, 'show'])
            ->defaults('report', 'categories')
            ->middleware('subscription:feature,advanced_reports');
        Route::get('/customers', [ReportingController::class, 'show'])
            ->defaults('report', 'customers')
            ->middleware('subscription:feature,advanced_reports');
        Route::get('/cashier-performance', [ReportingController::class, 'show'])
            ->defaults('report', 'cashier-performance')
            ->middleware('subscription:feature,advanced_reports');
        Route::get('/{report}', [ReportingController::class, 'show'])
            ->whereIn('report', [
                'sales',
                'pos-sales',
                'online-sales',
                'expenses',
                'inventory',
                'payments',
                'daily-sales',
                'monthly-sales',
            ]);
    });
