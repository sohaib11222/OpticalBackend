<?php

use App\Http\Controllers\Api\V1\StockEntryController;
use Illuminate\Support\Facades\Route;

Route::prefix('warehouse/stock-entries')->group(function () {
    Route::get('/', [StockEntryController::class, 'index']);
    Route::get('options', [StockEntryController::class, 'options']);
    Route::post('/', [StockEntryController::class, 'save']);
    Route::get('{id}', [StockEntryController::class, 'show'])->whereNumber('id');
    Route::put('{id}', [StockEntryController::class, 'save'])->whereNumber('id');
    Route::patch('{id}', [StockEntryController::class, 'save'])->whereNumber('id');
    Route::post('{id}/confirm', [StockEntryController::class, 'confirm'])->whereNumber('id');
    Route::post('{id}/correct', [StockEntryController::class, 'correct'])->whereNumber('id');
});
