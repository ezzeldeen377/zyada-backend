<?php


use Illuminate\Support\Facades\Route;
use Modules\AI\app\Http\Controllers\AIController;
use Modules\AI\app\Factory\AIEngineFactory;
use Modules\AI\app\Constants\AIEngine;
use Illuminate\Http\Request;
use Modules\AI\app\Services\ProductAutoFillService;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::group([], function () {
    Route::resource('ai', AIController::class)->names('ai');
});

Route::get('/test-ai', [\App\Http\Controllers\SystemUtilityController::class, 'testAi']);
