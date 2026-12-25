<?php

use App\Http\Controllers\Api\V1\InternalWarehouseReceivingController;
use Illuminate\Support\Facades\Route;

Route::get('internal-warehouse/orders/{orderId}/receiving', [InternalWarehouseReceivingController::class, 'review'])->whereNumber('orderId');
Route::post('internal-warehouse/orders/{orderId}/receiving', [InternalWarehouseReceivingController::class, 'confirm'])->whereNumber('orderId');
Route::get('internal-warehouse/receipts', [InternalWarehouseReceivingController::class, 'index']);
Route::get('internal-warehouse/receipts/{id}', [InternalWarehouseReceivingController::class, 'show'])->whereNumber('id');
Route::post('internal-warehouse/orders/{orderId}/discrepancies', [InternalWarehouseReceivingController::class, 'recordIssue'])->whereNumber('orderId');
