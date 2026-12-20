<?php

use App\Http\Controllers\Api\RestaurantSettingsController;
use App\Services\HealthService;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('restaurants/me', [RestaurantSettingsController::class, 'show']); // every role: receipts need the name and paper width
    Route::put('restaurants/me', [RestaurantSettingsController::class, 'update'])->middleware('can:manage_settings');
    Route::get('system/health', fn (HealthService $health) => response()->json(['success' => true, 'data' => $health->checks()]))->middleware('can:manage_settings');
});
