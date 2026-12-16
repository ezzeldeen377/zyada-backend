<?php

use Illuminate\Support\Facades\Route;

use Modules\AI\app\Http\Controllers\Api\ProductAutoFillController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::group(['prefix' => 'ai', 'as' => 'ai.','middleware'=>['vendor.api','actch:vendor_app']], function () {
    // Route::get('generate-food-data', [ProductAutoFillController::class, 'getData']);
    Route::get('generate-title-and-description', [ProductAutoFillController::class, 'getTitleAndDescription'])->name('generate-title-and-description');
    Route::get('generate-other-data', [ProductAutoFillController::class, 'getOtherData'])->name('generate-other-data');
    Route::get('generate-variation-data', [ProductAutoFillController::class, 'getVariationData'])->name('generate-variation-data');
    Route::get('generate-title-suggestions', [ProductAutoFillController::class, 'generateTitleSuggestions'])->name('generate-title-suggestions');
    Route::post('generate-form-image', [ProductAutoFillController::class, 'analyzeImageAutoFill'])->name('generate-form-image');
});
