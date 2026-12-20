<?php

use App\Http\Controllers\Api\UploadController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'can:manage_menu'])->group(function () {
    Route::post('uploads/image', [UploadController::class, 'image']);
});