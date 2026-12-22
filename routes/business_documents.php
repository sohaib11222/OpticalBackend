<?php

use App\Http\Controllers\Api\V1\BusinessDocumentController;
use Illuminate\Support\Facades\Route;

Route::get('administration/business-documents', [BusinessDocumentController::class, 'index']);
Route::post('administration/business-documents', [BusinessDocumentController::class, 'save']);
Route::get('administration/business-documents/sources', [BusinessDocumentController::class, 'sources']);
Route::get('administration/business-documents/{id}', [BusinessDocumentController::class, 'show'])->whereNumber('id');
Route::patch('administration/business-documents/{id}', [BusinessDocumentController::class, 'save'])->whereNumber('id');
Route::get('administration/business-document-types', [BusinessDocumentController::class, 'types']);
Route::post('administration/business-document-types', [BusinessDocumentController::class, 'saveType']);
Route::patch('administration/business-document-types/{id}', [BusinessDocumentController::class, 'saveType'])->whereNumber('id');
