<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DeviceController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('verify', [AuthController::class, 'verify'])->middleware('throttle:10,1');
    Route::post('resend', [AuthController::class, 'resend'])->middleware('throttle:5,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('reset', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);

    Route::prefix('device')->group(function () {
        Route::get('config', [DeviceController::class, 'config']);
        Route::post('ingest', [DeviceController::class, 'ingest'])->middleware('throttle:120,1');
        Route::get('outbox', [DeviceController::class, 'outbox'])->middleware('throttle:120,1');
        Route::post('sent', [DeviceController::class, 'sent'])->middleware('throttle:120,1');
        Route::post('heartbeat', [DeviceController::class, 'heartbeat']);
    });
});
