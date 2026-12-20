<?php

use App\Http\Controllers\Api\ShiftController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'can:take_payments'])->group(function () {
    Route::get('shifts', [ShiftController::class, 'index']);
    Route::get('shifts/current', [ShiftController::class, 'current']);
    Route::get('shifts/{shift}', [ShiftController::class, 'show']);
    Route::post('shifts', [ShiftController::class, 'store']);
    Route::post('shifts/{shift}/movements', [ShiftController::class, 'move']);
    Route::post('shifts/{shift}/close', [ShiftController::class, 'close']);
});
