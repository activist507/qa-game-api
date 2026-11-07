<?php

use App\Http\Controllers\Api\AdminQuestionController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\DuelController;
use App\Http\Controllers\Api\GameSessionController;
use App\Http\Controllers\Api\TournamentController;
use App\Http\Middleware\EnsureAdmin;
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

    Route::prefix('tournaments')->middleware('throttle:120,1')->group(function () {
        Route::get('/', [TournamentController::class, 'index']);
        Route::get('{tournament}', [TournamentController::class, 'show'])->whereNumber('tournament');
        Route::post('{tournament}/play', [TournamentController::class, 'play'])->whereNumber('tournament');
    });

    Route::prefix('duels')->middleware('throttle:240,1')->group(function () {
        Route::post('queue', [DuelController::class, 'join']);
        Route::delete('queue', [DuelController::class, 'leaveQueue']);
        Route::get('active', [DuelController::class, 'active']);
        Route::get('{duel}', [DuelController::class, 'show'])->whereNumber('duel');
        Route::post('{duel}/answer', [DuelController::class, 'answer'])->whereNumber('duel');
        Route::post('{duel}/leave', [DuelController::class, 'leave'])->whereNumber('duel');
    });
});

// Question review: admins only.
Route::middleware(['auth:sanctum', EnsureAdmin::class])->prefix('admin')->group(function () {
    Route::get('stats', [AdminQuestionController::class, 'stats']);
    Route::get('questions', [AdminQuestionController::class, 'index']);
    Route::patch('questions/{question}', [AdminQuestionController::class, 'update']);
    Route::post('questions/bulk-status', [AdminQuestionController::class, 'bulkStatus']);
});
