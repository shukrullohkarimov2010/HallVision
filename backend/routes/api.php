<?php

use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\Auth\PasswordController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\TwoFactorController;
use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health', HealthController::class);

    // Public authentication endpoints (lockout/rate limits are enforced inside the controllers).
    Route::prefix('auth')->middleware('throttle:auth')->group(function () {
        Route::post('login', [LoginController::class, 'login']);
        Route::post('register', RegisterController::class);
        Route::post('two-factor/verify', [LoginController::class, 'verifyTwoFactor']);
        Route::post('password/forgot', [PasswordController::class, 'forgot']);
        Route::post('password/reset', [PasswordController::class, 'reset']);
    });

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::prefix('auth')->group(function () {
            Route::post('logout', [LoginController::class, 'logout']);
            Route::get('me', [MeController::class, 'show']);
            Route::patch('me', [MeController::class, 'update']);
            Route::post('two-factor/enable', [TwoFactorController::class, 'enable']);
            Route::post('two-factor/confirm', [TwoFactorController::class, 'confirm']);
            Route::delete('two-factor', [TwoFactorController::class, 'disable']);
        });
    });
});
