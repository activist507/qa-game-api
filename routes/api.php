<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\GameSessionController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
});

Route::get('categories', [CategoryController::class, 'index']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('me', [AuthController::class, 'me']);

    Route::prefix('sessions')->middleware('throttle:120,1')->group(function () {
        Route::post('start', [GameSessionController::class, 'start']);
        Route::get('active', [GameSessionController::class, 'active']);
        Route::post('{session}/answer', [GameSessionController::class, 'answer']);
        Route::post('{session}/finish', [GameSessionController::class, 'finish']);
    });
});
