<?php

use App\Http\Controllers\Api\MenuCategoryController;
use App\Http\Controllers\Api\MenuItemController;
use App\Http\Controllers\Api\StationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('menu-categories', [MenuCategoryController::class, 'index']);

    Route::middleware('can:manage_menu')->group(function () {
        Route::post('menu-categories', [MenuCategoryController::class, 'store']);
        Route::put('menu-categories/{menu_category}', [MenuCategoryController::class, 'update']);
        Route::delete('menu-categories/{menu_category}', [MenuCategoryController::class, 'destroy']);
    });

    Route::get('stations', [StationController::class, 'index']);
    Route::apiResource('stations', StationController::class)->except(['index', 'show'])->middleware('can:manage_menu');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('menu-items', [MenuItemController::class, 'index']);

    Route::middleware('can:manage_menu')->group(function () {
        Route::post('menu-items', [MenuItemController::class, 'store']);
        Route::post('menu-items/bulk-prices', [MenuItemController::class, 'bulkPrices']);
        Route::patch('menu-items/bulk-availability', [MenuItemController::class, 'bulkAvailability']);
        Route::put('menu-items/{menu_item}', [MenuItemController::class, 'update']);
        Route::delete('menu-items/{menu_item}', [MenuItemController::class, 'destroy']);
    });

    Route::middleware('can:mark_sold_out')->group(function () {
        Route::patch('menu-items/{menu_item}/availability', [MenuItemController::class, 'toggleAvailability']);
    });
});