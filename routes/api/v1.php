<?php

use App\Http\Controllers\Api\V1\SystemController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [SystemController::class, 'health']);
Route::get('/version', [SystemController::class, 'version']);

$routeFiles = [
    'auth.php',
    'platform.php',
    'shop.php',
    'storefront.php',
    'product.php',
    'category.php',
    'inventory.php',
    'customer.php',
    'cart.php',
    'wishlist.php',
    'review.php',
    'checkout.php',
    'order.php',
    'payment.php',
    'pos.php',
    'discount.php',
    'expense.php',
    'bundle.php',
    'report.php',
    'subscription.php',
    'domain.php',
    'file.php',
    'notification.php',
    'audit-log.php',
];

foreach ($routeFiles as $routeFile) {
    require __DIR__.'/v1/'.$routeFile;
}
