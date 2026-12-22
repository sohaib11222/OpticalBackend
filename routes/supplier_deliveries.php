<?php

use App\Http\Controllers\Api\V1\SupplierDeliveryController;
use Illuminate\Support\Facades\Route;

Route::prefix('administration/supplier-deliveries')->group(function () {
    Route::get('/', [SupplierDeliveryController::class,'index']);
    Route::get('options', [SupplierDeliveryController::class,'options']);
    Route::post('/', [SupplierDeliveryController::class,'save']);
    Route::get('{id}', [SupplierDeliveryController::class,'show'])->whereNumber('id');
    Route::put('{id}', [SupplierDeliveryController::class,'save'])->whereNumber('id');
    Route::patch('{id}', [SupplierDeliveryController::class,'save'])->whereNumber('id');
    Route::post('{id}/confirm', [SupplierDeliveryController::class,'confirm'])->whereNumber('id');
    Route::post('{id}/correct', [SupplierDeliveryController::class,'correct'])->whereNumber('id');
});
