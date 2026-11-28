<?php

use App\Http\Controllers\Api\V1\AppReleaseController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DevicePushController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\HymnController;
use App\Http\Controllers\LiturgicalController;
use App\Http\Controllers\WhatsAppNotificationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.hybrid')->get('/user', function (Request $request) {
    return response()->json([
        'status' => 'success',
        'user' => $request->user()?->only([
            'id', 'full_name', 'phone', 'email', 'role', 'status',
            'church_name', 'deacon_rank', 'gender', 'stage_id',
            'grade_id', 'class_id', 'profile_pic', 'qr_code_token', 'points_balance',
        ]),
    ]);
});

// Mobile & API v1 Authentication
Route::prefix('v1/auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('auth.hybrid')->group(function () {
        Route::post('/bridge-token', [AuthController::class, 'bridgeToken']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

// Mobile & App Version Management API
Route::prefix('v1')->group(function () {
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('/app/version-check', [AppReleaseController::class, 'versionCheck']);
        Route::get('/app/releases', [AppReleaseController::class, 'publicIndex']);
        Route::get('/web-push/vapid-public-key', [DevicePushController::class, 'vapidPublicKey']);
    });

    Route::middleware(['auth.hybrid', 'throttle:60,1'])->group(function () {
        Route::get('/sync/bootstrap', [SyncController::class, 'bootstrap']);
        Route::get('/sync/changes', [SyncController::class, 'changes']);
        Route::post('/devices/push-token', [DevicePushController::class, 'registerDeviceToken']);
        Route::delete('/devices/push-token', [DevicePushController::class, 'unregisterDeviceToken']);
        Route::post('/web-push/subscribe', [DevicePushController::class, 'subscribeWebPush']);
        Route::delete('/web-push/subscribe', [DevicePushController::class, 'unsubscribeWebPush']);
    });

    Route::middleware(['auth.hybrid:admin', 'throttle:30,1'])->prefix('admin')->group(function () {
        Route::get('/releases', [AppReleaseController::class, 'adminIndex']);
        Route::post('/releases', [AppReleaseController::class, 'store']);
        Route::patch('/releases/{release}/status', [AppReleaseController::class, 'updateStatus']);
        Route::delete('/releases/{release}', [AppReleaseController::class, 'destroy']);
    });
});

// 1. Liturgical & Coptic Calendar API
Route::get('/liturgical/today', [LiturgicalController::class, 'today']);
Route::get('/liturgical/synaxarium', [LiturgicalController::class, 'synaxarium']);

// 2. WhatsApp Notification API (Throttled for abuse prevention)
Route::middleware('throttle:30,1')->group(function () {
    Route::post('/whatsapp/attendance', [WhatsAppNotificationController::class, 'notifyAttendance']);
    Route::post('/whatsapp/exam-result', [WhatsAppNotificationController::class, 'notifyExamResult']);
    Route::post('/whatsapp/roster', [WhatsAppNotificationController::class, 'notifyRoster']);
});

// 3. Hymns Library API
Route::get('/hymns', [HymnController::class, 'index']);
Route::get('/hymns/{id}', [HymnController::class, 'show']);
