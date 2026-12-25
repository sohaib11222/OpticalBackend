<?php

use App\Http\Controllers\Api\V1\InternalWarehouseController;
use Illuminate\Support\Facades\Route;

Route::prefix('internal-warehouse')->group(function () {
    Route::get('access', [InternalWarehouseController::class, 'access']);
    Route::get('products', [InternalWarehouseController::class, 'products']);
    Route::get('products/{id}', [InternalWarehouseController::class, 'product'])->whereNumber('id');
    Route::get('cart', [InternalWarehouseController::class, 'cart']);
    Route::get('quote', [InternalWarehouseController::class, 'quote']);
    Route::post('cart/items', [InternalWarehouseController::class, 'addCartItem']);
    Route::put('cart/items/{id}', [InternalWarehouseController::class, 'updateCartItem'])->whereNumber('id');
    Route::delete('cart/items/{id}', [InternalWarehouseController::class, 'removeCartItem'])->whereNumber('id');
    Route::post('checkout', [InternalWarehouseController::class, 'checkout'])->middleware('throttle:30,1');
    Route::get('checkout/{key}', [InternalWarehouseController::class, 'checkoutStatus'])->whereUuid('key');
    Route::get('orders', [InternalWarehouseController::class, 'orders']);
    Route::get('orders/{id}', [InternalWarehouseController::class, 'order'])->whereNumber('id');

});
require __DIR__.'/internal_warehouse_receiving.php';
