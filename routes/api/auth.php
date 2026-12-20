<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::get('setup', [AuthController::class, 'setupStatus']);

    // Public, rate-limited under the 'auth' limiter (5/min) defined
    // in Step 1's bootstrap/app.php — the actual brute-force target.
    Route::middleware('throttle:auth')->group(function () {
        Route::post('setup', [AuthController::class, 'setUp']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('reset-password/{token}', [AuthController::class, 'resetPassword']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::put('change-password', [AuthController::class, 'changePassword']);
    });
});