<?php

use App\Http\Controllers\Api\HeldOrderController;
use App\Http\Controllers\Api\OrderController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    // Read access for every authenticated role — kitchen needs the
    // list/detail for KDS, same as the Node build.
    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{order}', [OrderController::class, 'show']);

    Route::middleware('can:take_orders')->group(function () {
        Route::post('orders', [OrderController::class, 'store']);
        Route::get('held-orders', [HeldOrderController::class, 'index']);
        Route::post('held-orders', [HeldOrderController::class, 'store']);
        Route::put('held-orders/{id}', [HeldOrderController::class, 'update'])->whereNumber('id');
        Route::delete('held-orders/{id}', [HeldOrderController::class, 'destroy'])->whereNumber('id');
        Route::patch('orders/{order}/table', [OrderController::class, 'reallocateTable']);
        Route::post('orders/{order}/split', [OrderController::class, 'split']);
        Route::post('orders/{order}/merge', [OrderController::class, 'merge']);
        Route::put('orders/{order}/items', [OrderController::class, 'updateItems']);
        Route::patch('orders/{order}/customer', [OrderController::class, 'setCustomer']);
        Route::patch('orders/{order}/delivery', [OrderController::class, 'setDelivery']);
        Route::patch('orders/{order}/priority', [OrderController::class, 'setPriority']);
    });

    Route::post('orders/{order}/payments', [OrderController::class, 'pay'])->middleware('can:take_payments');
    Route::post('orders/{order}/refunds', [OrderController::class, 'refund'])->middleware('can:refund_orders');
    Route::patch('orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware('can:cancel_new_orders');
    Route::middleware('can:progress_orders')->group(function () {
        Route::patch('orders/{order}/items/status', [OrderController::class, 'progressItems']);
        Route::patch('orders/{order}/recall', [OrderController::class, 'recall']);
    });
    // OrderService checks which steps each role may take.
    Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus'])->middleware('can:serve_orders');
});