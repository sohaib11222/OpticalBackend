<?php
use App\Http\Controllers\Api\V1\SupplierCatalogueController;
use Illuminate\Support\Facades\Route;

Route::prefix('suppliers/{supplier}/catalogue')->whereNumber('supplier')->group(function(){
    Route::get('/',[SupplierCatalogueController::class,'index']);
    Route::get('items/{id}',[SupplierCatalogueController::class,'item'])->whereNumber('id');
    Route::get('profile',[SupplierCatalogueController::class,'profile']);
    Route::put('profile',[SupplierCatalogueController::class,'saveProfile']);
    Route::get('imports',[SupplierCatalogueController::class,'history']);
    Route::post('imports/preview',[SupplierCatalogueController::class,'preview'])->middleware('throttle:uploads');
    Route::get('imports/{id}',[SupplierCatalogueController::class,'import'])->whereNumber('id');
    Route::post('imports/{id}/commit',[SupplierCatalogueController::class,'commit'])->whereNumber('id')->middleware('throttle:uploads');
});
