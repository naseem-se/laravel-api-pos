<?php

use App\Http\Controllers\Api\TableController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('tables', [TableController::class, 'index']);

    Route::middleware('can:take_orders')->group(function () {
        Route::patch('tables/{table}/status', [TableController::class, 'updateStatus']);
        Route::patch('tables/{table}/join', [TableController::class, 'join']);
    });

    Route::middleware('can:manage_tables')->group(function () {
        Route::post('tables', [TableController::class, 'store']);
        Route::put('tables/{table}', [TableController::class, 'update']);
        Route::post('tables/{table}/new-code', [TableController::class, 'newCode']);
        Route::delete('tables/{table}', [TableController::class, 'destroy']);
    });
});