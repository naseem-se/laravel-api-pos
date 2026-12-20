<?php

use App\Http\Controllers\Api\ReportsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'can:view_reports'])->group(function () {
    Route::get('reports/summary', [ReportsController::class, 'summary']);
    Route::get('reports/today', [ReportsController::class, 'today']);
    Route::get('reports/tax', [ReportsController::class, 'tax']);
    Route::get('reports/cashiers', [ReportsController::class, 'cashiers']);
    Route::get('reports/stock', [ReportsController::class, 'stock']);
    Route::get('reports/export', [ReportsController::class, 'export']);
});