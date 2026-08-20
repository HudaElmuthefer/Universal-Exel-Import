<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ConnectionController;
use App\Http\Controllers\Api\DiscoveryController;
use App\Http\Controllers\Api\ExcelUploadController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\SchemaDiscoveryController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\TargetSystemController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json(['status' => 'ok']);
});

// مسارات المصادقة العامة (Public Auth Routes)
Route::post('/login', [AuthController::class, 'login']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);

// هذا المسار يستقبل النقر من الإيميل ويوجّه المستخدم مباشرة إلى صفحة React مع Token و Email
Route::get('/reset-password/{token}', function (Request $request, $token) {
    $email = urlencode($request->query('email', ''));
    return redirect("http://localhost:5173/reset-password?token={$token}&email={$email}");
})->name('password.reset');

// المسارات المحمية
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'me']);

    Route::apiResource('target-systems', TargetSystemController::class);
    Route::post('/target-systems/{targetSystem}/test-connection', [ConnectionController::class, 'test']);
    Route::get('/target-systems/{targetSystem}/schema/tables', [SchemaDiscoveryController::class, 'tables']);
    Route::get('/target-systems/{targetSystem}/schema/tables/{table}', [SchemaDiscoveryController::class, 'tableDetail']);

    Route::get('/discovery/browse', [DiscoveryController::class, 'browse']);
    Route::post('/discovery/local', [DiscoveryController::class, 'local']);
    Route::post('/discovery/remote', [DiscoveryController::class, 'remote']);

    Route::post('/excel/upload', [ExcelUploadController::class, 'upload']);

    Route::post('/import/suggest-table', [ImportController::class, 'suggestTable']);
    Route::post('/import/propose-mapping', [ImportController::class, 'proposeMapping']);
    Route::post('/import/interpret-mapping-edit', [ImportController::class, 'interpretMappingEdit']);
    Route::post('/import/preview', [ImportController::class, 'preview']);
    Route::post('/import/execute', [ImportController::class, 'execute']);

    Route::post('/query/ask', [ChatController::class, 'ask']);

    Route::get('/settings/gemini-key', [SettingsController::class, 'geminiKeyStatus']);
    Route::get('/settings/gemini-health', [SettingsController::class, 'geminiHealth']);
    Route::post('/settings/gemini-key', [SettingsController::class, 'updateGeminiKey']);

    Route::apiResource('users', UserController::class);
    Route::get('/roles', [UserController::class, 'roles']);
});