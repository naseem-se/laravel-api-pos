<?php

use App\Http\Controllers\Api\GuestController;
use App\Http\Controllers\Api\GuestOrderController;
use Illuminate\Support\Facades\Route;

// No sign-in: the code on the table is the key.
Route::prefix('guest/{token}')->group(function () {
    Route::get('/', [GuestController::class, 'menu']);
    Route::get('orders', [GuestController::class, 'sent']);
    Route::post('orders', [GuestController::class, 'send'])->middleware('throttle:guest-orders');
});

Route::middleware(['auth:sanctum', 'can:take_orders'])->group(function () {
    Route::get('guest-orders', [GuestOrderController::class, 'index']);
    Route::post('guest-orders/{guestOrder}/accept', [GuestOrderController::class, 'accept']);
    Route::post('guest-orders/{guestOrder}/decline', [GuestOrderController::class, 'decline']);
});
